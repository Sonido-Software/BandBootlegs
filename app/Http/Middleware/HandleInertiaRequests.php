<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            // Lazy, so a controller that switched bands (opening another band's
            // event) is reflected in the nav on that same response.
            'auth' => function () use ($request) {
                $user = $request->user();
                $band = $user?->currentBandIfAny();

                return [
                    'user' => $user,
                    // The band switcher's list and current pick.
                    'bands' => $user?->bands()->get(['bands.id', 'bands.name'])
                        ->map(fn ($b) => ['id' => $b->id, 'name' => $b->name]),
                    // owner gates the band menu's invite item (minting the link is owner-only).
                    'band' => $band ? ['id' => $band->id, 'name' => $band->name, 'owner' => $user->ownsBand($band)] : null,
                    // The user menu links here; share_token itself stays hidden on the model.
                    'publicPageUrl' => $band?->share_token
                        ? route('profile.shared', $band->share_token)
                        : null,
                ];
            },
        ];
    }
}
