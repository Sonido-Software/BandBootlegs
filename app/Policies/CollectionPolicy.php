<?php

namespace App\Policies;

use App\Models\Collection;
use App\Models\User;

/** Any member of the owning band has full access to its content. */
class CollectionPolicy
{
    public function view(User $user, Collection $collection): bool
    {
        return $user->belongsToBand($collection->band_id);
    }

    public function update(User $user, Collection $collection): bool
    {
        return $user->belongsToBand($collection->band_id);
    }

    public function delete(User $user, Collection $collection): bool
    {
        return $user->belongsToBand($collection->band_id);
    }
}
