<?php

namespace App\Support;

use App\Models\Track;
use Closure;

/** Where a song sits in its event's set, for the song page's title and previous/next. */
class SetPresenter
{
    /**
     * @param  Closure(Track): string  $trackShow
     * @return array<string, mixed>|null null when the song isn't in an event
     */
    public function around(Track $track, Closure $trackShow, bool $shared = false): ?array
    {
        if ($track->event === null) {
            return null;
        }

        $songs = $track->event->tracks()->get(['id', 'original_name']);
        $index = $songs->search(fn (Track $t) => $t->is($track));
        $link = fn (?Track $t) => $t ? ['name' => $t->original_name, 'url' => $trackShow($t)] : null;

        return [
            'event' => $track->event->name,
            // Members know which band they're in; a fan opening a song may not.
            'band' => $shared ? $track->event->band->name : null,
            'number' => $index + 1,
            'total' => $songs->count(),
            'previous' => $link($songs->get($index - 1)),
            'next' => $link($songs->get($index + 1)),
        ];
    }
}
