<?php

namespace App\Policies;

use App\Models\Track;
use App\Models\User;

/** Any member of the owning band has full access to its content. */
class TrackPolicy
{
    public function view(User $user, Track $track): bool
    {
        return $user->belongsToBand($track->band_id);
    }

    public function update(User $user, Track $track): bool
    {
        return $user->belongsToBand($track->band_id);
    }

    public function delete(User $user, Track $track): bool
    {
        return $user->belongsToBand($track->band_id);
    }
}
