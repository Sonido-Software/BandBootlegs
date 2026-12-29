<?php

namespace App\Http\Controllers;

use App\Models\Band;
use App\Models\ConnectedApp;
use App\Services\ConnectService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/** The page another app sends a band's owner to, and disconnecting it later. */
class ConnectController extends Controller
{
    use AuthorizesRequests;

    public function show(Request $request, ConnectService $connect): Response
    {
        $trip = $connect->resolve($request->query());
        $user = $request->user();

        return Inertia::render('Connect/Show', [
            'trip' => $trip,
            'cancelUrl' => $trip ? $connect->returnUrl($trip['return'], ['error' => 'cancelled', 'state' => $trip['state']]) : null,
            'bands' => $user->bands()
                ->wherePivot('role', Band::ROLE_OWNER)
                ->get(['bands.id', 'bands.name'])
                ->map(fn (Band $b) => ['id' => $b->id, 'name' => $b->name]),
            'currentBandId' => $user->currentBandIfAny()?->id,
        ]);
    }

    public function approve(Request $request, ConnectService $connect): SymfonyResponse
    {
        $trip = $connect->resolve($request->all());
        abort_if($trip === null, 422, 'This connection link is not valid.');

        $band = Band::findOrFail($request->validate(['band_id' => ['required', 'integer']])['band_id']);
        $this->authorize('update', $band);

        return Inertia::location($connect->approve($trip, $band, $request->user()));
    }

    public function destroy(Band $band, ConnectedApp $connectedApp): RedirectResponse
    {
        $this->authorize('update', $band);
        abort_unless($connectedApp->band_id === $band->id, 404);

        $connectedApp->delete();

        return back();
    }
}
