<?php

namespace App\Http\Controllers;

use App\Http\Requests\TrackGroupRequest;
use App\Models\Band;
use App\Models\Event;
use App\Models\Media;
use App\Models\Track;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Moves content from one of the user's bands to another they're also in. */
class BandTransferController extends Controller
{
    use AuthorizesRequests;

    public function track(Request $request, Track $track): RedirectResponse
    {
        $this->authorize('update', $track);
        $track->transferTo($this->targetBand($request, $track->band_id));

        return back();
    }

    /** Several songs ticked in the Library, all or none. */
    public function tracks(TrackGroupRequest $request): RedirectResponse
    {
        $band = $this->targetBand($request, $this->band($request)->id);
        DB::transaction(fn () => $request->tracks()->each(fn (Track $t) => $t->transferTo($band)));

        return back();
    }

    public function media(Request $request, Media $media): RedirectResponse
    {
        $this->authorize('update', $media);
        $media->transferTo($this->targetBand($request, $media->band_id));

        return back();
    }

    /** Lands on the event again, which switches the user to its new band. */
    public function event(Request $request, Event $event): RedirectResponse
    {
        $this->authorize('update', $event);
        $event->transferTo($this->targetBand($request, $event->band_id));

        return redirect()->route('events.show', $event->id);
    }

    private function targetBand(Request $request, int $fromBandId): Band
    {
        $validated = $request->validate([
            'band_id' => ['required', 'integer', Rule::in(array_diff($request->user()->bandIds(), [$fromBandId]))],
        ]);

        return Band::findOrFail($validated['band_id']);
    }
}
