<?php

namespace App\Http\Controllers;

use App\Models\Band;
use App\Models\ConnectedApp;
use App\Models\User;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class BandController extends Controller
{
    use AuthorizesRequests;

    /** Settings for the band the user is working in. */
    public function edit(Request $request): Response
    {
        $band = $this->band($request);
        $canManage = $request->user()->ownsBand($band);

        return Inertia::render('Bands/Edit', [
            'band' => [
                'id' => $band->id,
                'name' => $band->name,
                // The token is hidden on the model, so pass the public link explicitly.
                'share_url' => $band->share_token ? route('profile.shared', $band->share_token) : null,
            ],
            'canManage' => $canManage,
            'inviteUrl' => $canManage && $band->invite_token ? route('bands.join', $band->invite_token) : null,
            'apps' => $canManage ? $band->connectedApps()->active()->oldest()->get()->map(fn (ConnectedApp $app) => [
                'id' => $app->id,
                'name' => $app->appName(),
                'external_name' => $app->external_name,
                'connected_at' => $app->created_at->toIso8601String(),
            ]) : [],
            'members' => $band->members()
                ->orderByPivot('created_at')
                ->get(['users.id', 'users.name', 'users.email'])
                ->map(fn (User $u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'role' => $u->pivot->role,
                ]),
        ]);
    }

    /** Start a new band and switch to it. */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate(['name' => ['required', 'string', 'max:255']]);

        $band = $request->user()->createBand(trim($validated['name']));
        $request->user()->switchBand($band);

        return redirect()->route('events.index');
    }

    public function update(Request $request, Band $band): RedirectResponse
    {
        $this->authorize('update', $band);

        $validated = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $band->update(['name' => trim($validated['name'])]);

        return back();
    }

    /**
     * Change which band the app shows. Detail pages belong to one band, so
     * landing back on one after a switch would just switch back; go to Events.
     */
    public function switch(Request $request, Band $band): RedirectResponse
    {
        $this->authorize('view', $band);

        $request->user()->switchBand($band);

        return redirect()->route('events.index');
    }

    /** Mint (once) the one link that shares all of this band's events. */
    public function share(Request $request, Band $band): JsonResponse
    {
        $this->authorize('update', $band);

        if (! $band->share_token) {
            $band->update(['share_token' => Str::random(32)]);
        }

        return response()->json(['share_url' => route('profile.shared', $band->share_token)]);
    }

    /** Revoke the band's public page; individual event/track/media shares are untouched. */
    public function unshare(Request $request, Band $band): SymfonyResponse
    {
        $this->authorize('update', $band);

        $band->update(['share_token' => null]);

        return response()->noContent();
    }
}
