<?php

namespace App\Services;

use App\Models\Band;
use App\Models\Track;
use App\Models\TrackChannel;
use App\Services\Concerns\InteractsWithS3;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Owns where track audio lives and how it is read and written. Centralises the
 * one piece of real complexity in track handling: the difference between an S3
 * backend (presigned/redirected, off-origin) and a local disk (signed app
 * endpoint, served in-process). The S3 plumbing is shared with media via
 * {@see InteractsWithS3}.
 */
class TrackStorage
{
    use InteractsWithS3;

    /**
     * Mint the object keys for one track's channel group. The browser encodes
     * each channel to mono Opus and a peaks envelope locally, then uploads them
     * straight to these keys; the source WAV never leaves the machine. Keys are
     * grouped under a shared ULID and band-scoped so the whole set lives
     * together and ownership is derivable from the prefix before any Track row
     * exists.
     *
     * @return array{group:string, channels: list<array{index:int, opus_key:string, peaks_key:string}>}
     */
    public function channelGroupKeys(Band $band, int $count): array
    {
        $group = (string) Str::ulid();
        $channels = [];

        for ($i = 0; $i < $count; $i++) {
            $pad = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            $channels[] = [
                'index' => $i,
                'opus_key' => "bands/{$band->id}/{$group}/ch{$pad}.webm",
                'peaks_key' => "bands/{$band->id}/{$group}/ch{$pad}.peaks.json",
            ];
        }

        return ['group' => $group, 'channels' => $channels];
    }

    /**
     * Presign a single direct-to-bucket PUT for an already-minted key. On S3 the
     * browser PUTs straight to R2; on a local disk it PUTs to a signed app
     * endpoint that streams the body to disk.
     *
     * @return array{url:string, headers:array<string,string>}
     */
    public function presignPut(string $key, string $contentType): array
    {
        if (! $this->isS3()) {
            return [
                'url' => URL::temporarySignedRoute(
                    'tracks.upload-put',
                    now()->addMinutes(30),
                    ['key' => $key],
                ),
                'headers' => [],
            ];
        }

        /** @var AwsS3V3Adapter $disk */
        $disk = $this->disk();

        $signed = $disk->temporaryUploadUrl(
            $key,
            now()->addMinutes(30),
            ['ContentType' => $contentType],
        );

        return ['url' => $signed['url'], 'headers' => $signed['headers']];
    }

    /**
     * The crossorigin mode the channel audio elements must use. Presigned R2
     * URLs carry no cookies, so they load anonymously; the in-app channel
     * route is cookie-authenticated and same-origin, so it sends credentials.
     * Either way the source is CORS-clean, so per-channel mixing can run.
     */
    public function streamCrossOrigin(): string
    {
        return $this->isS3() ? 'anonymous' : 'use-credentials';
    }

    /**
     * Owner page: presigned per-channel Opus URL (CORS-clean for the mixer,
     * baked into the page). Shared/local pages always go through the in-app
     * stream route so a revoked share token instantly stops working.
     */
    public function channelStreamUrl(TrackChannel $channel, string $localRoute, bool $shared = false): string
    {
        if ($this->isS3() && ! $shared) {
            return $this->disk()->temporaryUrl($channel->s3_key, now()->addHours(6));
        }

        return $localRoute;
    }

    /** Same rules as {@see channelStreamUrl}, applied to the channel's peaks JSON. */
    public function channelPeaksUrl(TrackChannel $channel, string $localRoute, bool $shared = false): ?string
    {
        if ($channel->peaks_s3_key === null) {
            return null;
        }

        if ($this->isS3() && ! $shared) {
            return $this->disk()->temporaryUrl($channel->peaks_s3_key, now()->addHours(6));
        }

        return $localRoute;
    }

    /**
     * Build the playback response for a single channel's Opus stream. Mirrors
     * {@see streamResponse}: presign-and-redirect on S3, range-aware file on
     * local. Content-Type is fixed to audio/webm — the encoder we run in the
     * transcode job emits WebM-containerised Opus.
     */
    public function channelStreamResponse(TrackChannel $channel): SymfonyResponse
    {
        if ($this->isS3()) {
            /** @var AwsS3V3Adapter $disk */
            $disk = $this->disk();

            return redirect()->away($disk->temporaryUrl($channel->s3_key, now()->addMinutes(30)));
        }

        $disk = $this->disk();
        abort_unless($disk->exists($channel->s3_key), 404);

        return response()->file($disk->path($channel->s3_key), [
            'Content-Type' => 'audio/webm',
        ]);
    }

    /**
     * A fresh key for the track's stereo version, beside its channels. New for
     * every render, so one in use is never overwritten.
     */
    public function mixKeyFor(TrackChannel $channel): string
    {
        return dirname($channel->s3_key).'/mix-'.Str::ulid().'.m4a';
    }

    /** The track's stereo version: redirected on S3, range-aware file on local. */
    public function mixStreamResponse(Track $track): SymfonyResponse
    {
        abort_if($track->mix_key === null, 404);

        if ($this->isS3()) {
            /** @var AwsS3V3Adapter $disk */
            $disk = $this->disk();

            return redirect()->away($disk->temporaryUrl($track->mix_key, now()->addMinutes(30)));
        }

        $disk = $this->disk();
        abort_unless($disk->exists($track->mix_key), 404);

        return response()->file($disk->path($track->mix_key), ['Content-Type' => 'audio/mp4']);
    }

    public function channelPeaksResponse(TrackChannel $channel): SymfonyResponse
    {
        abort_if($channel->peaks_s3_key === null, 404);

        if ($this->isS3()) {
            /** @var AwsS3V3Adapter $disk */
            $disk = $this->disk();

            return redirect()->away($disk->temporaryUrl($channel->peaks_s3_key, now()->addMinutes(30)));
        }

        $disk = $this->disk();
        abort_unless($disk->exists($channel->peaks_s3_key), 404);

        return response()->file($disk->path($channel->peaks_s3_key), ['Content-Type' => 'application/json']);
    }
}
