<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes a batch of bucket objects whose rows are already gone (a deleted
 * band takes its content rows with it through FK cascades, which fire no
 * model events). Queued because a band can own thousands of objects and S3
 * deletes them one request at a time.
 */
class DeleteStoredObjects implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @param  list<string>  $keys */
    public function __construct(public array $keys) {}

    public function handle(): void
    {
        // Missing keys are fine: delete is idempotent, so a retry after a
        // partial run just skips what's already gone.
        Storage::disk(config('filesystems.tracks_disk'))->delete($this->keys);
    }
}
