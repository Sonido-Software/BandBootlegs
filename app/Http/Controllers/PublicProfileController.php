<?php

namespace App\Http\Controllers;

use App\Models\Band;
use App\Models\Event;
use App\Models\Media;
use App\Models\Track;
use App\Models\TrackChannel;
use App\Services\MediaStorage;
use App\Services\TrackStorage;
use App\Support\EventLinkContext;
use App\Support\EventPresenter;
use App\Support\SetPresenter;
use App\Support\TrackPresenter;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The public, unauthenticated face of a band's `share_token`: one link that
 * lists all its events and streams each event's tracks/media — all authorized
 * by the single band token, scoped to rows the band owns. This never touches
 * per-event share tokens; it is an independent access path.
 */
class PublicProfileController extends Controller
{
    public function __construct(
        private TrackStorage $tracks,
        private MediaStorage $media,
        private EventPresenter $presenter,
        private TrackPresenter $trackPresenter,
        private SetPresenter $setPresenter,
    ) {}

    public function show(Band $band): Response
    {
        $events = $band->events()
            ->withCount(['tracks', 'media'])
            ->orderByRaw('event_date is null, event_date desc')
            ->latest()
            ->get()
            ->map(fn (Event $e) => [
                'id' => $e->id,
                'name' => $e->name,
                'type' => $e->type,
                'event_date' => $e->event_date?->toDateString(),
                'location' => $e->location,
                'tracks_count' => $e->tracks_count,
                'media_count' => $e->media_count,
            ]);

        return Inertia::render('Profile/Shared', [
            'name' => $band->name,
            'shareToken' => $band->share_token,
            'events' => $events,
            'types' => Event::TYPES,
        ]);
    }

    public function showEvent(Band $band, Event $event): Response
    {
        abort_unless($event->band_id === $band->id, 404);

        $event->load(['tracks' => fn ($q) => $q->forCards(), 'media' => fn ($q) => $q->latest()]);

        return Inertia::render('Events/Shared', [
            'breadcrumbs' => [$this->profileCrumb($band)],
            'event' => $this->presenter->event($event, EventLinkContext::profileShare($band->share_token, $event)),
        ]);
    }

    // --- Token-scoped public streaming -------------------------------------
    // Every item is double-checked: it must belong to this event, and the event
    // must belong to the token's band.

    public function showTrack(Band $band, Event $event, Track $track): Response
    {
        abort_unless($event->band_id === $band->id && $track->event_id === $event->id, 404);
        $track->load('channels');

        return Inertia::render('Tracks/Show', [
            'canEdit' => false,
            'set' => $this->setPresenter->around(
                $track,
                fn (Track $t) => route('profile.shared.track-show', [$band->share_token, $event->id, $t->id]),
                shared: true,
            ),
            'breadcrumbs' => [
                $this->profileCrumb($band),
                ['label' => $event->name, 'href' => route('profile.shared.event', [$band->share_token, $event->id])],
            ],
            'templates' => [],
            'track' => $this->trackPresenter->show(
                $track,
                fn (TrackChannel $c) => route('profile.shared.channels.stream', [$band->share_token, $event->id, $track->id, $c->channel_index]),
                fn (TrackChannel $c) => route('profile.shared.channels.peaks', [$band->share_token, $event->id, $track->id, $c->channel_index]),
                shared: true,
            ),
        ]);
    }

    public function streamMix(Band $band, Event $event, Track $track): SymfonyResponse
    {
        abort_unless($event->band_id === $band->id && $track->event_id === $event->id, 404);

        return $this->tracks->mixStreamResponse($track);
    }

    public function streamChannel(Band $band, Event $event, Track $track, int $channel): SymfonyResponse
    {
        abort_unless($event->band_id === $band->id && $track->event_id === $event->id, 404);
        $row = $track->channels()->where('channel_index', $channel)->first();
        abort_unless($row !== null, 404);

        return $this->tracks->channelStreamResponse($row);
    }

    public function peaksChannel(Band $band, Event $event, Track $track, int $channel): SymfonyResponse
    {
        abort_unless($event->band_id === $band->id && $track->event_id === $event->id, 404);
        $row = $track->channels()->where('channel_index', $channel)->first();
        abort_unless($row !== null, 404);

        return $this->tracks->channelPeaksResponse($row);
    }

    public function streamMedia(Band $band, Event $event, Media $media): SymfonyResponse
    {
        abort_unless($event->band_id === $band->id && $media->event_id === $event->id, 404);

        return $this->media->streamResponse($media->playbackKey(), $media->playbackMime());
    }

    public function thumbMedia(Band $band, Event $event, Media $media): SymfonyResponse
    {
        abort_unless($event->band_id === $band->id && $media->event_id === $event->id && $media->thumb_key, 404);

        return $this->media->streamResponse($media->thumb_key, 'image/jpeg');
    }

    public function downloadMedia(Band $band, Event $event, Media $media): SymfonyResponse
    {
        abort_unless($event->band_id === $band->id && $media->event_id === $event->id, 404);

        return $this->media->downloadResponse($media);
    }

    public function downloadAllMedia(Band $band, Event $event): SymfonyResponse
    {
        abort_unless($event->band_id === $band->id, 404);
        $event->load('media');

        return $this->media->zipDownloadResponse($event, $event->name.'.zip');
    }

    /**
     * The band's public page as a breadcrumb parent, labelled the way the page
     * titles itself ("Sam's events").
     *
     * @return array{label: string, href: string}
     */
    private function profileCrumb(Band $band): array
    {
        $name = trim($band->name);
        $label = $name === '' ? 'Events' : (preg_match('/s$/i', $name) ? "{$name}' events" : "{$name}'s events");

        return ['label' => $label, 'href' => route('profile.shared', $band->share_token)];
    }
}
