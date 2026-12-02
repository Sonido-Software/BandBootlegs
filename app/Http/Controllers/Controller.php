<?php

namespace App\Http\Controllers;

use App\Models\Band;
use Illuminate\Http\Request;

abstract class Controller
{
    /** The band the signed-in user is working in; listings and new content are scoped to it. */
    protected function band(Request $request): Band
    {
        return $request->user()->currentBand();
    }

    /**
     * Opening something from another of the user's bands switches to that
     * band, so the nav, Library, and New menu all match what's on screen.
     */
    protected function enterBand(Request $request, int $bandId): void
    {
        $user = $request->user();

        if ($user->current_band_id !== $bandId) {
            $user->switchBand(Band::findOrFail($bandId));
        }
    }
}
