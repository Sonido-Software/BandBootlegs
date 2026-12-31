<?php

namespace App\Models;

use App\Models\Concerns\BindsNumericIds;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Event extends Model
{
    use BindsNumericIds, HasFactory;

    /** The selectable event kinds, shared with validation and the UI. */
    public const TYPES = ['live_show', 'rehearsal', 'studio_session', 'other'];

    protected $fillable = [
        'band_id',
        'user_id',
        'name',
        'type',
        'event_date',
        'location',
        'description',
        'share_token',
        'external_ref',
        'external_url',
    ];

    protected $casts = [
        'event_date' => 'date',
    ];

    public function band(): BelongsTo
    {
        return $this->belongsTo(Band::class);
    }

    /** Who created it; null for anonymous contributions or a deleted account. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Its songs, in set order. */
    public function tracks(): HasMany
    {
        return $this->hasMany(Track::class)->orderBy('position')->orderBy('id');
    }

    public function media(): HasMany
    {
        return $this->hasMany(Media::class);
    }

    /**
     * Its page in the connected app that asked for it.
     *
     * @return array{name: string, url: string}|null
     */
    public function appLink(): ?array
    {
        if ($this->external_url === null || $this->external_ref === null) {
            return null;
        }

        $app = Str::before($this->external_ref, ':');

        return ['name' => config("services.connect.{$app}.name", $app), 'url' => $this->external_url];
    }

    /** Contribution links that let people upload into this event without an account. */
    public function invites(): HasMany
    {
        return $this->hasMany(EventInvite::class);
    }

    /**
     * Hand the event and everything in it to another band. Items leave the old
     * band's collections; share and contribution links keep working.
     */
    public function transferTo(Band $band): void
    {
        DB::transaction(function () use ($band) {
            foreach ([$this->tracks(), $this->media()] as $items) {
                DB::table('collectables')
                    ->where('collectable_type', $items->getRelated()->getMorphClass())
                    ->whereIn('collectable_id', $items->clone()->select('id'))
                    ->delete();
                $items->update(['band_id' => $band->id]);
            }

            // The app that asked for it is connected to the old band only.
            $this->update(['band_id' => $band->id, 'external_ref' => null, 'external_url' => null]);
        });
    }
}
