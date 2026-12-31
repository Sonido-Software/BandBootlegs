<?php

namespace App\Jobs;

use App\Models\Track;
use App\Models\TrackChannel;
use App\Services\TrackStorage;
use App\Support\StereoMix;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * Makes the stereo version of a track that the show pages play, from its saved
 * mix. The channels are only read. Each render gets a new key, so the old
 * version keeps playing until the new one is recorded.
 */
class RenderMix implements ShouldQueue
{
    use Queueable;

    /** Points in the player's waveform. */
    private const int PEAKS = 240;

    /** Sample rate of the mono copy the waveform is measured from. */
    private const int PEAKS_RATE = 8000;

    public int $timeout = 1800;

    public int $tries = 2;

    /** The track may be deleted before this runs; then there's nothing to do. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public Track $track) {}

    public function handle(TrackStorage $storage): void
    {
        $mix = $this->track->default_mix;
        $channels = $this->track->channels()->get();
        if ($channels->isEmpty()) {
            return;
        }

        $sources = [];
        $output = tempnam(sys_get_temp_dir(), 'waves_mix_');
        $pcm = tempnam(sys_get_temp_dir(), 'waves_pcm_');

        try {
            $gains = [];
            foreach ($this->channelsToMix($mix, $channels) as [$channel, $gain]) {
                $sources[] = $storage->downloadToTemp($channel->s3_key);
                $gains[] = $gain;
            }

            $this->render($sources, StereoMix::filterGraph($gains), $output, $pcm);

            $key = $storage->mixKeyFor($channels->first());
            $handle = fopen($output, 'rb');
            $storage->put($key, $handle);
            if (is_resource($handle)) {
                fclose($handle);
            }
            // The disk reports a failed write as nothing at all; retry rather
            // than point the track at a file that isn't there.
            if (! $storage->exists($key)) {
                throw new \RuntimeException("Unable to store the stereo version: {$key}");
            }

            $unused = $this->record($key, $mix, $this->peaks($pcm));
            if ($unused !== null) {
                $storage->delete($unused);
            }
        } finally {
            foreach ([...$sources, $output, $pcm] as $file) {
                @unlink($file);
            }
        }
    }

    /**
     * Channels the mix silences are left out, except when that is all of them:
     * the silent song still needs its length.
     *
     * @param  array<int, array<string, mixed>>|null  $mix
     * @param  Collection<int, TrackChannel>  $channels
     * @return list<array{TrackChannel, array{left: float, right: float}}>
     */
    private function channelsToMix(?array $mix, Collection $channels): array
    {
        $gains = StereoMix::gains($mix, $channels->max('channel_index') + 1);
        $pairs = $channels->map(fn (TrackChannel $c) => [$c, $gains[$c->channel_index]]);
        $audible = $pairs->filter(fn (array $pair) => $pair[1]['left'] + $pair[1]['right'] > 0);

        return ($audible->isEmpty() ? $pairs->take(1) : $audible)->values()->all();
    }

    /**
     * Point the track at its new version. Returns the key that is now unused:
     * the previous version, or the new one if the track was deleted or its mix
     * changed while this ran (that save queued a render of its own).
     *
     * @param  array<int, array<string, mixed>>|null  $mix
     * @param  list<int>  $peaks
     */
    private function record(string $key, ?array $mix, array $peaks): ?string
    {
        return DB::transaction(function () use ($key, $mix, $peaks) {
            $track = Track::whereKey($this->track->getKey())->lockForUpdate()->first();
            if (! $track || $track->default_mix != $mix) {
                return $key;
            }

            $old = $track->mix_key;
            $track->update(['mix_key' => $key, 'mix_peaks' => $peaks]);

            return $old;
        });
    }

    /**
     * AAC in MP4, which every phone browser plays, plus a small mono PCM copy
     * for the waveform.
     *
     * @param  list<string>  $sources
     */
    private function render(array $sources, string $graph, string $output, string $pcm): void
    {
        $process = new Process([
            'ffmpeg', '-y', '-nostdin', '-loglevel', 'error',
            ...array_merge(...array_map(fn (string $s) => ['-i', $s], $sources)),
            '-filter_complex', $graph.';[mix]asplit[out][wave]',
            '-map', '[out]', '-c:a', 'aac', '-b:a', '192k', '-movflags', '+faststart', '-f', 'mp4', $output,
            '-map', '[wave]', '-ac', '1', '-ar', (string) self::PEAKS_RATE, '-f', 's16le', $pcm,
        ]);
        $process->setTimeout(1500);
        $process->mustRun();
    }

    /**
     * The loudest sample in each slice of the song, 0–100, scaled so the
     * loudest slice is 100.
     *
     * @return list<int>
     */
    private function peaks(string $pcm): array
    {
        $samples = intdiv((int) filesize($pcm), 2);
        $size = max(1, (int) ceil($samples / self::PEAKS));
        $peaks = [];

        $handle = fopen($pcm, 'rb');
        while (($chunk = fread($handle, $size * 2)) !== false && strlen($chunk) > 1) {
            $values = unpack('s*', $chunk);
            $peaks[] = max(max($values), -min($values));
        }
        fclose($handle);

        $loudest = max([1, ...$peaks]);

        return array_map(fn (int $p) => (int) round($p / $loudest * 100), $peaks);
    }
}
