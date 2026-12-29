<?php

namespace App\Models;

use App\Models\Concerns\BindsNumericIds;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Another app's standing permission to create events in one band
 * (docs/connected-apps.md). Its bearer token reaches that band and nothing else.
 */
class ConnectedApp extends Model
{
    use BindsNumericIds;

    protected $fillable = [
        'band_id',
        'created_by',
        'app',
        'external_id',
        'external_name',
        'code_hash',
        'code_challenge',
        'code_expires_at',
        'token_hash',
        'last_used_at',
    ];

    protected $hidden = ['code_hash', 'code_challenge', 'token_hash'];

    protected $casts = [
        'code_expires_at' => 'datetime',
        'last_used_at' => 'datetime',
    ];

    public function band(): BelongsTo
    {
        return $this->belongsTo(Band::class);
    }

    /** Approved and collected: the app holds a token. */
    public function scopeActive(Builder $query): void
    {
        $query->whereNotNull('token_hash');
    }

    public function appName(): string
    {
        return config("services.connect.{$this->app}.name", $this->app);
    }
}
