<?php

namespace App\Models;

use App\Models\Concerns\BindsNumericIds;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChannelTemplate extends Model
{
    use BindsNumericIds, HasFactory;

    protected $fillable = [
        'band_id',
        'user_id',
        'name',
        'labels',
    ];

    protected $casts = [
        'labels' => 'array',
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
}
