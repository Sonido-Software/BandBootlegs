<?php

namespace App\Models\Concerns;

use App\Models\Band;
use Illuminate\Support\Facades\DB;

/** For items (tracks, media) that can sit in an event and in collections. */
trait TransfersBetweenBands
{
    /**
     * Hand this item to another band. Its event and collections belong to the
     * old band, so it leaves them; its own share link keeps working. Stored
     * objects stay where they are: keys record where an upload started, and
     * rows, not keys, decide who owns it afterwards.
     */
    public function transferTo(Band $band): void
    {
        DB::transaction(function () use ($band) {
            $this->collections()->detach();
            $this->update(['band_id' => $band->id, 'event_id' => null]);
        });
    }
}
