<?php

namespace App\Services;

use App\Models\Band;
use App\Models\ConnectedApp;
use App\Models\Event;
use App\Models\EventInvite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Events a connected app asks for (docs/connected-apps.md). */
class ConnectedEventService
{
    /**
     * The event for the app's reference: the one it made or took before, else
     * the band's only event of that kind on that date (someone got there
     * first by hand), else a new one. An existing event only gets the link to
     * the app's page for it; what people wrote is never edited.
     *
     * @param  array{ref: string, name: string, type: string, date: string, location?: string|null, url?: string|null}  $data
     */
    public function findOrCreate(ConnectedApp $connection, array $data): Event
    {
        $ref = "{$connection->app}:{$data['ref']}";

        return DB::transaction(function () use ($connection, $data, $ref): Event {
            // One at a time per band, so two requests can't both create it.
            $band = Band::whereKey($connection->band_id)->lockForUpdate()->firstOrFail();

            if ($event = $band->events()->where('external_ref', $ref)->first()) {
                return isset($data['url']) ? tap($event)->update(['external_url' => $data['url']]) : $event;
            }

            $sameDay = $band->events()
                ->whereDate('event_date', $data['date'])
                ->where('type', $data['type'])
                ->limit(2)
                ->get();

            if ($sameDay->count() === 1 && $sameDay->first()->external_ref === null) {
                return tap($sameDay->first())->update(['external_ref' => $ref, 'external_url' => $data['url'] ?? null]);
            }

            return $band->events()->create([
                'user_id' => $connection->created_by,
                'name' => $data['name'],
                'type' => $data['type'],
                'event_date' => $data['date'],
                'location' => $data['location'] ?? null,
                'external_ref' => $ref,
                'external_url' => $data['url'] ?? null,
            ]);
        });
    }

    /**
     * A working upload link for the event, good for $days: the one this app
     * already has, with its time extended, unless a member turned it off.
     */
    public function uploadLink(ConnectedApp $connection, Event $event, int $days): EventInvite
    {
        $expires = now()->addDays($days);
        $invite = $event->invites()
            ->where('connected_app_id', $connection->id)
            ->whereNull('revoked_at')
            ->latest('id')
            ->first();

        if ($invite) {
            return tap($invite)->update(['expires_at' => $expires]);
        }

        return $event->invites()->create([
            'connected_app_id' => $connection->id,
            'created_by' => $connection->created_by,
            'token' => Str::random(40),
            'label' => $connection->appName(),
            'expires_at' => $expires,
        ]);
    }
}
