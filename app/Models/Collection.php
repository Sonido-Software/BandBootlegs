<?php

namespace App\Models;

use App\Models\Concerns\BindsNumericIds;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

/**
 * A cross-event collection: a curated, shareable set of tracks and media pulled
 * from any of the owner's events. Membership is polymorphic (the `collectables`
 * pivot), kept distinct from the `event_id` folder relationship on purpose.
 */
class Collection extends Model
{
    use BindsNumericIds, HasFactory;

    protected $fillable = [
        'band_id',
        'user_id',
        'name',
        'description',
        'share_token',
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

    // Items show in the order they were added; without an explicit order the
    // database is free to return them by whatever index it walks.
    public function tracks(): MorphToMany
    {
        return $this->morphedByMany(Track::class, 'collectable', 'collectables')->withTimestamps()->orderByPivot('id');
    }

    public function media(): MorphToMany
    {
        return $this->morphedByMany(Media::class, 'collectable', 'collectables')->withTimestamps()->orderByPivot('id');
    }
}
