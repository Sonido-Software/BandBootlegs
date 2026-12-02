<?php

namespace App\Policies;

use App\Models\Event;
use App\Models\User;

/** Any member of the owning band has full access to its content. */
class EventPolicy
{
    public function view(User $user, Event $event): bool
    {
        return $user->belongsToBand($event->band_id);
    }

    public function update(User $user, Event $event): bool
    {
        return $user->belongsToBand($event->band_id);
    }

    public function delete(User $user, Event $event): bool
    {
        return $user->belongsToBand($event->band_id);
    }
}
