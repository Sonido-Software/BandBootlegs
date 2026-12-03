<?php

namespace App\Http\Controllers;

use App\Models\Band;
use App\Models\User;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Who is in a band: the join link, accepting it, roles, removing and leaving.
 * The invite link is the access control, like the public page's token, so
 * there's no email step; the owner rotates it to cut off a leaked one.
 */
class BandMemberController extends Controller
{
    use AuthorizesRequests;

    /** Mint a fresh join link, retiring any earlier one. */
    public function createInvite(Band $band): JsonResponse
    {
        $this->authorize('update', $band);

        $band->update(['invite_token' => Str::random(32)]);

        return response()->json(['invite_url' => route('bands.join', $band->invite_token)]);
    }

    public function destroyInvite(Band $band): SymfonyResponse
    {
        $this->authorize('update', $band);

        $band->update(['invite_token' => null]);

        return response()->noContent();
    }

    /**
     * The join page. Guests are sent to sign up or log in and come back here
     * (the intended URL); members already in the band just go to it.
     */
    public function show(Request $request, string $token): Response|RedirectResponse
    {
        $band = Band::where('invite_token', $token)->first();
        $user = $request->user();

        if ($band && $user?->belongsToBand($band)) {
            $user->switchBand($band);

            return redirect()->route('events.index');
        }

        if ($band && ! $user) {
            redirect()->setIntendedUrl($request->url());
        }

        return Inertia::render('Bands/Join', [
            'band' => $band ? [
                'name' => $band->name,
                'members' => $band->members()->count(),
            ] : null,
            'token' => $token,
        ]);
    }

    public function join(Request $request, string $token): RedirectResponse
    {
        $band = Band::where('invite_token', $token)->firstOrFail();

        $request->user()->joinBand($band);
        $request->user()->switchBand($band);

        return redirect()->route('events.index');
    }

    public function updateRole(Request $request, Band $band, User $member): RedirectResponse
    {
        $this->authorize('update', $band);
        abort_unless($member->belongsToBand($band), 404);

        $role = $request->validate([
            'role' => ['required', Rule::in([Band::ROLE_OWNER, Band::ROLE_MEMBER])],
        ])['role'];

        if ($role === Band::ROLE_MEMBER) {
            $this->ensureAnotherOwner($band, $member, 'A band needs an owner. Make someone else an owner first.');
        }

        $band->members()->updateExistingPivot($member->id, ['role' => $role]);

        return back();
    }

    /** Owners remove anyone; anyone may remove themselves (leave). */
    public function destroy(Request $request, Band $band, User $member): RedirectResponse
    {
        $this->authorize('removeMember', [$band, $member]);
        abort_unless($member->belongsToBand($band), 404);

        $leaving = $request->user()->is($member);

        if ($band->members()->count() === 1) {
            throw ValidationException::withMessages([
                'members' => "You're the only member, so there's no one to hand the band to.",
            ]);
        }

        $this->ensureAnotherOwner($band, $member, $leaving
            ? 'Make someone else an owner before you leave.'
            : 'A band needs an owner. Make someone else an owner first.');

        $band->members()->detach($member->id);
        $member->forgetBandIds();
        $request->user()->forgetBandIds();

        if ($member->current_band_id === $band->id) {
            $member->forceFill(['current_band_id' => null])->save();
        }

        return $leaving ? redirect()->route('events.index') : back();
    }

    /** Refuse when $member is the band's last owner. */
    private function ensureAnotherOwner(Band $band, User $member, string $message): void
    {
        $others = $band->owners()->where('users.id', '!=', $member->id)->exists();

        if (! $others && $band->owners()->where('users.id', $member->id)->exists()) {
            throw ValidationException::withMessages(['members' => $message]);
        }
    }
}
