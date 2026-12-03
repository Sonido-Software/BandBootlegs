<?php

namespace App\Models;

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
    use HasFactory;

    public const ROLE_OWNER = 'owner';

    public const ROLE_MEMBER = 'member';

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

    public function channelTemplates(): HasMany
    {
        return $this->hasMany(ChannelTemplate::class);
    }
}
