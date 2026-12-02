<?php

namespace App\Policies;

use App\Models\Media;
use App\Models\User;

/** Any member of the owning band has full access to its content. */
class MediaPolicy
{
    public function view(User $user, Media $media): bool
    {
        return $user->belongsToBand($media->band_id);
    }

    public function update(User $user, Media $media): bool
    {
        return $user->belongsToBand($media->band_id);
    }

    public function delete(User $user, Media $media): bool
    {
        return $user->belongsToBand($media->band_id);
    }
}
