<?php

namespace App\Http\Controllers;

use App\Http\Requests\ApplyLabelsToEventRequest;
use App\Http\Requests\ApplyMixToEventRequest;
use App\Http\Requests\StoreTrackRequest;
use App\Http\Requests\TrackGroupRequest;
use App\Http\Requests\UpdateTrackRequest;
use App\Jobs\RenderMix;
use App\Models\Track;
use App\Models\TrackChannel;
use App\Services\TrackStorage;
use App\Support\SetPresenter;
use App\Support\TrackPresenter;
use App\Support\UploadKey;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class TrackController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private TrackStorage $storage,
        private TrackPresenter $presenter,
        private SetPresenter $setPresenter,
    ) {}

    public function index(Request $request): Response
    {
        // `?unfiled=1` narrows the Library to tracks that aren't in an event.
        $unfiled = $request->boolean('unfiled');
        $band = $this->band($request);

        $tracks = $band
            ->tracks()
            ->when($unfiled, fn ($q) => $q->whereNull('event_id'))
            ->with('event:id,name')
            // select() must come before withExists() — withExists appends its
            // subquery column via addSelect, and a later explicit select()
            // would drop it, leaving channels_exists null (always "Processing").
            ->select(['id', 'event_id', 'original_name', 'size', 'duration_seconds', 'created_at'])
            ->withExists('channels')
            ->latest()
            ->get()
            ->map(fn (Track $t) => [
                'id' => $t->id,
                'name' => $t->original_name,
                'size' => $t->size,
                'duration_seconds' => $t->duration_seconds,
                // Channels exist once the browser-side upload has finalised.
                'ready' => (bool) $t->channels_exists,
                'event_id' => $t->event_id,
                'event' => $t->event ? ['id' => $t->event->id, 'name' => $t->event->name] : null,
                'created_at' => $t->created_at?->toIso8601String(),
            ]);

        return Inertia::render('Tracks/Index', [
            'tracks' => $tracks,
            'unfiled' => $unfiled,
            'unfiledCount' => $band->tracks()->whereNull('event_id')->count(),
            'events' => $band
                ->events()
                ->latest()
                ->get(['id', 'name'])
                ->map(fn ($e) => ['id' => $e->id, 'name' => $e->name]),
        ]);
    }

    public function show(Request $request, Track $track): Response
    {
        $this->authorize('view', $track);
        $this->enterBand($request, $track->band_id);
        $track->load('channels', 'event:id,name', 'band');

        return Inertia::render('Tracks/Show', [
            'canEdit' => true,
            'set' => $this->setPresenter->around($track, fn (Track $t) => route('tracks.show', $t->id)),
            // Parents follow the data, not how the user got here: a track in an
            // event sits under that event wherever it was opened from.
            'breadcrumbs' => $track->event
                ? [
                    ['label' => 'Events', 'href' => route('events.index')],
                    ['label' => $track->event->name, 'href' => route('events.show', $track->event->id)],
                ]
                : [['label' => 'Library', 'href' => route('tracks.index')]],
            'templates' => $track->band
                ->channelTemplates()
                ->latest()
                ->get(['id', 'name', 'labels']),
            // The band's other tracks with a saved default mix and a matching
            // channel count — candidates to "Copy mix from".
            'mixSources' => $this->mixSourcesFor($request, $track),
            // The track's event and how many of its other tracks an "Apply to
            // all tracks in event" (mix or channel names) would reach.
            'eventSiblings' => $this->eventSiblingsFor($request, $track),
            'track' => array_merge(
                $this->presenter->show(
                    $track,
                    fn (TrackChannel $c) => route('tracks.channels.stream', [$track->id, $c->channel_index]),
                    fn (TrackChannel $c) => route('tracks.channels.peaks', [$track->id, $c->channel_index]),
                    shared: false,
                ),
                ['share_url' => $track->share_token ? route('tracks.shared', $track->share_token) : null],
            ),
        ]);
    }

    public function showShared(Track $track): Response
    {
        $track->load('channels');

        return Inertia::render('Tracks/Show', [
            'canEdit' => false,
            'templates' => [],
            'track' => $this->presenter->show(
                $track,
                fn (TrackChannel $c) => route('tracks.shared-channels.stream', [$track->share_token, $c->channel_index]),
                fn (TrackChannel $c) => route('tracks.shared-channels.peaks', [$track->share_token, $c->channel_index]),
                shared: true,
            ),
        ]);
    }

    public function share(Request $request, Track $track): JsonResponse
    {
        $this->authorize('update', $track);

        if (! $track->share_token) {
            $track->update(['share_token' => Str::random(32)]);
        }

        return response()->json(['share_url' => route('tracks.shared', $track->share_token)]);
    }

    public function unshare(Request $request, Track $track): SymfonyResponse
    {
        $this->authorize('update', $track);

        $track->update(['share_token' => null]);

        return response()->noContent();
    }

    public function update(UpdateTrackRequest $request, Track $track): JsonResponse
    {
        $data = $request->validated();
        $changes = [];

        // Only touch fields the request actually sent — a rename must not clear
        // labels, and a label save must not blank the name.
        if (array_key_exists('original_name', $data)) {
            $changes['original_name'] = trim($data['original_name']);
        }

        if (array_key_exists('event_id', $data)) {
            $changes['event_id'] = $data['event_id'];
        }

        if (array_key_exists('channel_labels', $data)) {
            // Normalise blank entries to null and drop any beyond the channel count.
            $changes['channel_labels'] = $this->normalizeLabels($data['channel_labels'], (int) $track->channels_count);
        }

        if (array_key_exists('default_mix', $data)) {
            // null clears the saved mix.
            $changes['default_mix'] = $data['default_mix'] === null
                ? null
                : $this->normalizeMix($data['default_mix'], (int) $track->channels_count);
        }

        $track->update($changes);

        // The show pages play a stereo version made from this mix.
        if ($track->wasChanged('default_mix')) {
            RenderMix::dispatch($track);
        }

        return response()->json([
            'name' => $track->original_name,
            'channel_labels' => $track->channel_labels,
            'default_mix' => $track->default_mix,
        ]);
    }

    /**
     * Save one mix as the default on this track and every other track in its
     * event with the same channel count. Positional mixes don't translate
     * across different channel layouts, so mismatched tracks are skipped.
     */
    public function applyMixToEvent(ApplyMixToEventRequest $request, Track $track): JsonResponse
    {
        abort_if($track->event_id === null, 422, 'This track is not in an event.');

        $mix = $this->normalizeMix($request->validated('default_mix'), (int) $track->channels_count);

        $targets = $this->eventTracksMatching($request, $track)->get();
        $targets->each(function (Track $target) use ($mix) {
            $target->update(['default_mix' => $mix]);
            RenderMix::dispatch($target);
        });

        return response()->json([
            'default_mix' => $mix,
            'updated' => $targets->count(),
        ]);
    }

    /** Copy channel names onto this track and its event's same-layout tracks, as applyMixToEvent does for mixes. */
    public function applyLabelsToEvent(ApplyLabelsToEventRequest $request, Track $track): JsonResponse
    {
        abort_if($track->event_id === null, 422, 'This track is not in an event.');

        $labels = $this->normalizeLabels($request->validated('channel_labels'), (int) $track->channels_count);

        return response()->json([
            'channel_labels' => $labels,
            'updated' => $this->eventTracksMatching($request, $track)->update(['channel_labels' => json_encode($labels)]),
        ]);
    }

    /**
     * Stream a single transcoded Opus channel of an authed-user-owned track.
     * The channel lookup is by `(track_id, channel_index)` rather than the
     * row's own PK so the URL stays opaque to the storage layout.
     */
    public function streamChannel(Track $track, int $channel): SymfonyResponse
    {
        $this->authorize('view', $track);

        return $this->storage->channelStreamResponse($this->channelOr404($track, $channel));
    }

    public function peaksChannel(Track $track, int $channel): SymfonyResponse
    {
        $this->authorize('view', $track);

        return $this->storage->channelPeaksResponse($this->channelOr404($track, $channel));
    }

    /** Channel stream for a per-track public share link — token-bound, no auth. */
    public function streamSharedChannel(Track $track, int $channel): SymfonyResponse
    {
        return $this->storage->channelStreamResponse($this->channelOr404($track, $channel));
    }

    public function peaksSharedChannel(Track $track, int $channel): SymfonyResponse
    {
        return $this->storage->channelPeaksResponse($this->channelOr404($track, $channel));
    }

    /** The stereo version the show pages play. */
    public function streamMix(Track $track): SymfonyResponse
    {
        $this->authorize('view', $track);

        return $this->storage->mixStreamResponse($track);
    }

    private function channelOr404(Track $track, int $channelIndex): TrackChannel
    {
        $channel = $track->channels()->where('channel_index', $channelIndex)->first();
        abort_unless($channel !== null, 404);

        return $channel;
    }

    /**
     * Candidate source tracks for "Copy mix from…": the band's other tracks with
     * a saved default_mix and the same channel count.
     *
     * @return array<int, array<string, mixed>>
     */
    private function mixSourcesFor(Request $request, Track $track): array
    {
        $channels = (int) $track->channels_count;
        if ($channels < 1) {
            return [];
        }

        return $track->band
            ->tracks()
            ->whereKeyNot($track->id)
            ->whereNotNull('default_mix')
            ->where('channels_count', $channels)
            ->select(['id', 'original_name', 'default_mix'])
            ->latest()
            ->get()
            ->map(fn (Track $t) => [
                'id' => $t->id,
                'name' => $t->original_name,
                'default_mix' => $t->default_mix,
            ])
            ->all();
    }

    /**
     * The track's event name with counts of its other tracks that share this
     * track's channel count (`matching`) or don't (`skipped`); null when the
     * track isn't in an event.
     *
     * @return array<string, mixed>|null
     */
    private function eventSiblingsFor(Request $request, Track $track): ?array
    {
        if ($track->event_id === null) {
            return null;
        }

        $siblings = $track->band
            ->tracks()
            ->where('event_id', $track->event_id)
            ->whereKeyNot($track->id)
            ->pluck('channels_count');

        $matching = $siblings->filter(fn ($c) => (int) $c === (int) $track->channels_count)->count();

        return [
            'name' => $track->event?->name,
            'matching' => $matching,
            'skipped' => $siblings->count() - $matching,
        ];
    }

    /**
     * The tracks in this track's event (itself included) that share
     * its channel count — the targets of the apply-to-event actions.
     */
    private function eventTracksMatching(Request $request, Track $track): HasMany
    {
        return $track->band
            ->tracks()
            ->where('event_id', $track->event_id)
            ->where('channels_count', (int) $track->channels_count);
    }

    /**
     * Blank labels become null and anything past the channel count is dropped.
     *
     * @param  array<int, string|null>  $labels
     * @return array<int, string|null>
     */
    private function normalizeLabels(array $labels, int $channels): array
    {
        return collect($labels)
            ->take($channels)
            ->map(fn ($label) => filled(trim((string) $label)) ? trim((string) $label) : null)
            ->all();
    }

    /**
     * Trim a client mix to the channel count and coerce types so the client
     * always reads back the same shape it writes (and shared viewers get
     * something safe to apply).
     *
     * @param  array<int, array<string, mixed>>  $mix
     * @return array<int, array<string, mixed>>
     */
    private function normalizeMix(array $mix, int $channels): array
    {
        return collect($mix)
            ->take($channels)
            ->map(function ($entry) {
                // Per-channel preamp trim in dB, snapped to 5 dB steps in
                // [0, 20] — there's a real risk of clipping above that, and
                // a quiet track usually only needs +5–+15 to put the fader
                // back in a useful range.
                $boost = (int) round(((float) ($entry['boost'] ?? 0)) / 5) * 5;
                $boost = max(0, min(20, $boost));

                return [
                    'level' => (int) round(max(0, min(100, (float) $entry['level']))),
                    'pan' => (int) round(max(-100, min(100, (float) $entry['pan']))),
                    'muted' => (bool) $entry['muted'],
                    'solo' => (bool) ($entry['solo'] ?? false),
                    'boost' => $boost,
                ];
            })
            ->all();
    }

    /**
     * Mint upload targets for a new track's channels. The browser encodes each
     * channel to mono Opus + a peaks envelope locally, then PUTs them straight
     * to the returned keys; store() finalises the set into Track + TrackChannel
     * rows. The source WAV is never uploaded.
     */
    public function initChannels(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'channels' => ['required', 'integer', 'min:1', 'max:64'],
        ]);

        $minted = $this->storage->channelGroupKeys($this->band($request), $validated['channels']);

        $targets = array_map(fn (array $c) => [
            'index' => $c['index'],
            'opus_key' => $c['opus_key'],
            'opus' => $this->storage->presignPut($c['opus_key'], 'audio/webm'),
            'peaks_key' => $c['peaks_key'],
            'peaks' => $this->storage->presignPut($c['peaks_key'], 'application/json'),
        ], $minted['channels']);

        return response()->json(['group' => $minted['group'], 'targets' => $targets]);
    }

    /**
     * Delete an uploaded object whose finalisation (store) failed. The bytes
     * are already in the bucket but no Track row references them, so without
     * this a failed finalise would orphan a (potentially multi-gigabyte)
     * object forever. Authorised by the owner-encoding key, since no row exists.
     */
    public function cleanup(Request $request): SymfonyResponse
    {
        $validated = $request->validate(['key' => ['required', 'string']]);
        $this->assertOwnsKey($request, $validated['key']);

        // Only orphans: a key a saved channel points at stays put, even if the
        // client wrongly believes its finalise failed.
        abort_if(
            TrackChannel::where('s3_key', $validated['key'])->orWhere('peaks_s3_key', $validated['key'])->exists(),
            409,
        );

        $this->storage->delete($validated['key']);

        return response()->noContent();
    }

    /**
     * A track key encodes its band; reject any outside the current band. The
     * only authorisation the upload endpoints need, since no Track row exists
     * yet.
     */
    private function assertOwnsKey(Request $request, string $key): void
    {
        abort_unless(UploadKey::matches(UploadKey::channel($this->band($request)->id), $key), 403);
    }

    public function uploadPut(Request $request): \Illuminate\Http\Response
    {
        $key = (string) $request->query('key', '');
        $this->assertOwnsKey($request, $key);

        $this->storage->put($key, $request->getContent(asResource: true));

        return response()->noContent();
    }

    /**
     * Finalise a browser-encoded multi-channel upload: every channel's Opus and
     * peaks objects are already in the bucket (uploaded against the keys minted
     * by initChannels), so we just verify they exist and are owner-scoped, then
     * create the Track and its TrackChannel rows. No server-side transcode.
     */
    public function store(StoreTrackRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $user = $request->user();
        $band = $this->band($request);
        $channels = $data['channels'];

        // A key keeps its original band's prefix after a transfer, so the
        // prefix alone mustn't let that band claim a saved track's objects.
        $keys = [...array_column($channels, 'opus_key'), ...array_column($channels, 'peaks_key')];
        abort_if(
            TrackChannel::whereIn('s3_key', $keys)->orWhereIn('peaks_s3_key', $keys)->exists(),
            409,
            'This upload is already saved.',
        );

        foreach ($channels as $c) {
            abort_unless($this->storage->exists($c['opus_key']), 422, 'A channel upload is missing in storage.');
            abort_unless($this->storage->exists($c['peaks_key']), 422, 'A channel peaks file is missing in storage.');
        }

        $track = DB::transaction(function () use ($user, $band, $data, $channels) {
            $track = $band->tracks()->create([
                'user_id' => $user->id,
                'event_id' => $data['event_id'] ?? null,
                's3_key' => null,
                'original_name' => $data['original_name'],
                'mime' => 'audio/webm',
                'size' => array_sum(array_column($channels, 'size')),
                'channels_count' => count($channels),
                'sample_rate' => $data['sample_rate'],
                'duration_seconds' => $data['duration_seconds'],
                'channel_labels' => array_map(fn ($c) => $c['label'] ?? null, $channels),
            ]);

            foreach ($channels as $c) {
                $track->channels()->create([
                    'channel_index' => $c['index'],
                    's3_key' => $c['opus_key'],
                    'peaks_s3_key' => $c['peaks_key'],
                    'label' => $c['label'] ?? null,
                    'size' => $c['size'],
                ]);
            }

            return $track;
        });

        RenderMix::dispatch($track);

        // Stay on whichever page the upload came from (track list or an event).
        return back();
    }

    public function destroy(Track $track): RedirectResponse
    {
        $this->authorize('delete', $track);
        $this->deleteWithFiles($track);

        return back();
    }

    /** Several songs ticked in the Library. */
    public function destroyMany(TrackGroupRequest $request): RedirectResponse
    {
        $request->tracks()->each($this->deleteWithFiles(...));

        return back();
    }

    private function deleteWithFiles(Track $track): void
    {
        // Channel rows cascade on track delete; storage cleanup is
        // best-effort and survives a missing key.
        foreach ($track->storageKeys() as $key) {
            $this->storage->delete($key);
        }

        $track->delete();
    }
}
