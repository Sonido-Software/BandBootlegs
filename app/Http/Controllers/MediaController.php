<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SignsDirectUploads;
use App\Http\Requests\MediaUploadUrlRequest;
use App\Http\Requests\StoreMediaRequest;
use App\Jobs\GenerateThumbnail;
use App\Jobs\TranscodeVideo;
use App\Models\Media;
use App\Services\MediaStorage;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class MediaController extends Controller
{
    use AuthorizesRequests;
    use SignsDirectUploads;

    public function __construct(private MediaStorage $storage) {}

    /** Every video in the current band, across events, as a flat sortable list. */
    public function index(Request $request): Response
    {
        return $this->library($request, 'video');
    }

    /** Every photo in the current band, across events, as a grid. */
    public function photos(Request $request): Response
    {
        return $this->library($request, 'image');
    }

    /** Videos per page in the Library's Videos table. */
    private const VIDEOS_PER_PAGE = 25;

    /** Sortable Videos columns: the table's field name => the database column. */
    private const VIDEO_SORTS = [
        'name' => 'original_name',
        'duration' => 'duration',
        'size' => 'size',
        'created_at' => 'created_at',
    ];

    /**
     * The Library's photo and video tabs. `?unfiled=1` narrows to items that
     * aren't in an event, so loose uploads have somewhere to be found. Videos
     * are paginated and sorted here, so a sort covers every page, not just the
     * one on screen; photos are still one grid.
     */
    private function library(Request $request, string $kind): Response
    {
        $unfiled = $request->boolean('unfiled');
        $sort = $kind === 'video' && array_key_exists($request->query('sort'), self::VIDEO_SORTS)
            ? $request->query('sort')
            : null;
        $dir = $request->query('dir') === 'asc' ? 'asc' : 'desc';

        $query = $this->band($request)
            ->media()
            ->where('kind', $kind)
            ->when($unfiled, fn ($q) => $q->whereNull('event_id'))
            ->with('event:id,name');

        if ($sort) {
            // Column and direction are both whitelisted above. Missing values
            // (a duration not probed yet) sink to the end either way.
            $query->orderByRaw(self::VIDEO_SORTS[$sort]." {$dir} nulls last")->orderByDesc('id');
        } else {
            $query->latest()->orderByDesc('id');
        }

        $page = $kind === 'video'
            ? $query->paginate(self::VIDEOS_PER_PAGE)->withQueryString()
            : null;

        $items = ($page ? $page->getCollection() : $query->get())
            ->map(fn (Media $m) => [
                'id' => $m->id,
                'name' => $m->original_name,
                'kind' => $m->kind,
                'size' => $m->size,
                'duration' => $m->duration,
                // Videos are playable once TranscodeVideo has finished; images are ready on upload.
                'ready' => $m->kind !== 'video' || $m->playback_key !== null,
                'url' => $this->storage->objectUrl($m->playbackKey(), route('media.stream', $m->id)),
                'thumb_url' => $this->storage->objectUrl($m->thumb_key, route('media.thumb', $m->id)),
                'download_url' => route('media.download', $m->id),
                'event' => $m->event ? ['id' => $m->event->id, 'name' => $m->event->name] : null,
                'contributor_name' => $m->contributor_name,
                'created_at' => $m->created_at?->toIso8601String(),
            ])
            ->values();

        return Inertia::render('Media/Index', [
            'kind' => $kind,
            'items' => $items,
            'unfiled' => $unfiled,
            'sort' => $sort,
            'dir' => $dir,
            'pagination' => $page ? [
                'page' => $page->currentPage(),
                'perPage' => $page->perPage(),
                'total' => $page->total(),
            ] : null,
        ]);
    }

    public function uploadUrl(MediaUploadUrlRequest $request): array
    {
        return $this->storage->uploadTarget(
            $this->band($request),
            $request->validated('content_type'),
            Media::extensionForMime($request->validated('content_type')),
        );
    }

    protected function uploadStorage(): MediaStorage
    {
        return $this->storage;
    }

    protected function newUploadKey(Request $request, string $contentType): string
    {
        return $this->storage->newMediaKey($this->band($request), Media::extensionForMime($contentType));
    }

    /**
     * A media key encodes its band; reject any outside the current band. The
     * only authorisation the upload endpoints need, since no Media row exists yet.
     */
    protected function assertCanWriteKey(Request $request, string $key): void
    {
        abort_unless(
            str_starts_with($key, 'media/bands/'.$this->band($request)->id.'/'),
            403,
        );
    }

    public function store(StoreMediaRequest $request): RedirectResponse
    {
        $key = $request->validated('s3_key');

        abort_unless($this->storage->exists($key), 422, 'Upload not found in storage.');

        $mime = $request->validated('mime');

        $media = $this->band($request)->media()->create([
            'user_id' => $request->user()->id,
            's3_key' => $key,
            'event_id' => $request->validated('event_id'),
            'original_name' => $request->validated('original_name'),
            'mime' => $mime,
            'size' => $request->validated('size'),
            'kind' => Media::kindForMime($mime),
        ]);

        if ($media->kind === 'image') {
            GenerateThumbnail::dispatch($media);
        } elseif ($media->kind === 'video') {
            TranscodeVideo::dispatch($media);
        }

        return back();
    }

    public function stream(Media $media): SymfonyResponse
    {
        $this->authorize('view', $media);

        return $this->storage->streamResponse($media->playbackKey(), $media->playbackMime());
    }

    public function thumb(Media $media): SymfonyResponse
    {
        $this->authorize('view', $media);
        abort_unless($media->thumb_key, 404);

        return $this->storage->streamResponse($media->thumb_key, 'image/jpeg');
    }

    public function download(Media $media): SymfonyResponse
    {
        $this->authorize('view', $media);

        return $this->storage->downloadResponse($media);
    }

    public function rotate(Request $request, Media $media): RedirectResponse
    {
        $this->authorize('update', $media);
        abort_unless($media->kind === 'video', 422, 'Only videos can be rotated.');

        $direction = $request->validate(['direction' => ['required', 'in:cw,ccw']])['direction'];

        // Turn the currently-displayed orientation a quarter-turn and re-encode.
        $delta = $direction === 'ccw' ? 270 : 90;
        $media->update(['rotation' => (($media->rotation ?? 0) + $delta) % 360]);

        TranscodeVideo::dispatch($media);

        return back();
    }

    public function destroy(Media $media): RedirectResponse
    {
        $this->authorize('delete', $media);

        $this->storage->delete($media->s3_key);
        if ($media->playback_key) {
            $this->storage->delete($media->playback_key);
        }
        if ($media->thumb_key) {
            $this->storage->delete($media->thumb_key);
        }
        $media->delete();

        return back();
    }

    public function share(Request $request, Media $media): JsonResponse
    {
        $this->authorize('update', $media);

        if (! $media->share_token) {
            $media->update(['share_token' => Str::random(32)]);
        }

        return response()->json(['share_url' => route('media.shared', $media->share_token)]);
    }

    public function unshare(Request $request, Media $media): SymfonyResponse
    {
        $this->authorize('update', $media);

        $media->update(['share_token' => null]);

        return response()->noContent();
    }

    public function showShared(Media $media): Response
    {
        return Inertia::render('Media/Shared', [
            'media' => [
                'name' => $media->original_name,
                'kind' => $media->kind,
                'mime' => $media->mime,
                'width' => $media->width,
                'height' => $media->height,
                'url' => $this->storage->objectUrl($media->playbackKey(), route('media.shared-stream', $media->share_token), shared: true),
            ],
        ]);
    }

    public function streamShared(Media $media): SymfonyResponse
    {
        return $this->storage->streamResponse($media->playbackKey(), $media->playbackMime());
    }
}
