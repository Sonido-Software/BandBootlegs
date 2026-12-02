<?php

namespace App\Policies;

use App\Models\Event;
use App\Models\EventInvite;
use App\Models\User;

/**
 * Only members of an event's band may mint or revoke its contribution links. Contributors
 * never touch these endpoints — they are authorized by the token itself on the
 * public routes, where no policy runs.
 */
class EventInvitePolicy
{
    /** Mint a new invite for an event in one of the user's bands. */
    public function create(User $user, Event $event): bool
    {
        return $user->belongsToBand($event->band_id);
    }

    /** Revoke an invite on an event in one of the user's bands. */
    public function delete(User $user, EventInvite $invite): bool
    {
        return $user->belongsToBand($invite->event->band_id);
    }
}
