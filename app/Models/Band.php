<?php

namespace App\Models;

use App\Jobs\DeleteStoredObjects;
use App\Models\Concerns\BindsNumericIds;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The owner of all content. Users reach a band's events, library, and
 * collections through membership; `share_token` is the band's public page and
 * `invite_token` its join link.
 */
class Band extends Model
{
    use BindsNumericIds, HasFactory;

    public const ROLE_OWNER = 'owner';

    public const ROLE_MEMBER = 'member';

    protected static function booted(): void
    {
        // Tracks and media go with the band through FK cascades, which fire no
        // model events, so their bucket objects have to be collected here
        // while the rows still exist.
        static::deleting(function (Band $band) {
            $keys = $band->tracks()->with('channels')->get()->flatMap->storageKeys()
                ->merge($band->media()->get()->flatMap->storageKeys())
                ->values()->all();

            foreach (array_chunk($keys, 500) as $chunk) {
                DeleteStoredObjects::dispatch($chunk);
            }
        });
    }

    protected $fillable = ['name', 'share_token', 'invite_token'];

    protected $hidden = ['share_token', 'invite_token'];

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('role')->withTimestamps();
    }

    public function owners(): BelongsToMany
    {
        return $this->members()->wherePivot('role', self::ROLE_OWNER);
    }

    public function events(): HasMany
    {
        return $this->hasMany(Event::class);
    }

    public function tracks(): HasMany
    {
        return $this->hasMany(Track::class);
    }

    public function media(): HasMany
    {
        return $this->hasMany(Media::class);
    }

    public function collections(): HasMany
    {
        return $this->hasMany(Collection::class);
    }

    /** Other apps allowed to create events here. */
    public function connectedApps(): HasMany
    {
        return $this->hasMany(ConnectedApp::class);
    }

    public function channelTemplates(): HasMany
    {
        return $this->hasMany(ChannelTemplate::class);
    }
}
