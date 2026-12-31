<?php

namespace App\Support;

/**
 * Turns a track's saved mix into the ffmpeg filter graph that sums its mono
 * channels to stereo. Mirrors the browser mixer (composables/useMixer.js): trim
 * then fader, solo beats everything unsoloed, and Web Audio's equal-power pan.
 */
class StereoMix
{
    /**
     * Left and right gain per channel. A channel the mix says nothing about
     * plays at full level in the centre, as the mixer opens it.
     *
     * @param  array<int, array<string, mixed>>|null  $mix
     * @return list<array{left: float, right: float}>
     */
    public static function gains(?array $mix, int $channels): array
    {
        $entries = array_map(fn (int $i) => $mix[$i] ?? [], $channels > 0 ? range(0, $channels - 1) : []);
        $anySolo = collect($entries)->contains(fn (array $e) => (bool) ($e['solo'] ?? false));

        return array_map(function (array $e) use ($anySolo) {
            $audible = ! ($e['muted'] ?? false) && (! $anySolo || ($e['solo'] ?? false));
            $gain = $audible ? (($e['level'] ?? 100) / 100) * 10 ** (($e['boost'] ?? 0) / 20) : 0.0;
            $angle = ((($e['pan'] ?? 0) / 100) + 1) / 2 * M_PI / 2;

            return ['left' => $gain * cos($angle), 'right' => $gain * sin($angle)];
        }, $entries);
    }

    /**
     * The filter graph over inputs 0..n-1, ending in [mix]. The limiter holds
     * back the peaks a sum of many full-level channels would clip.
     *
     * @param  list<array{left: float, right: float}>  $gains
     */
    public static function filterGraph(array $gains): string
    {
        $graph = '';
        $pads = '';

        foreach ($gains as $i => $g) {
            $graph .= sprintf('[%d:a]aresample=48000,pan=stereo|c0=%.6F*c0|c1=%.6F*c0[c%d];', $i, $g['left'], $g['right'], $i);
            $pads .= "[c{$i}]";
        }

        // normalize=0: amix would otherwise turn every channel down by the channel count.
        return $graph.$pads.'amix=inputs='.count($gains).':normalize=0:duration=longest,alimiter=limit=0.95:level=0:latency=1[mix]';
    }
}
