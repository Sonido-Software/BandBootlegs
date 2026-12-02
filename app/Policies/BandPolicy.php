<?php

namespace App\Policies;

use App\Models\Band;
use App\Models\User;

/** Members work in the band; only its owner changes the band itself. */
class BandPolicy
{
    public function view(User $user, Band $band): bool
    {
        return $user->belongsToBand($band);
    }

    public function update(User $user, Band $band): bool
    {
        return $user->ownsBand($band);
    }
}
