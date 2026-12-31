<?php

namespace App\Console\Commands;

use App\Jobs\RenderMix;
use App\Models\Track;
use Illuminate\Console\Command;

class RenderMixes extends Command
{
    protected $signature = 'tracks:render-mixes {--force : Render again even if a stereo version already exists}';

    protected $description = 'Queue the stereo version of every song that has none';

    public function handle(): void
    {
        $query = Track::whereHas('channels');

        if (! $this->option('force')) {
            $query->whereNull('mix_key');
        }

        $count = $query->count();

        if ($count === 0) {
            $this->info('Every song already has a stereo version.');

            return;
        }

        $this->info("Queueing the stereo version of {$count} song(s)…");

        // By id: on a sync queue each job fills mix_key as it goes, which would
        // shift the pages of an offset-based walk past songs.
        $query->eachById(fn (Track $track) => RenderMix::dispatch($track));

        $this->info('Done. Run `artisan queue:work` if the worker is not already running.');
    }
}
