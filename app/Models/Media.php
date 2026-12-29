<?php

namespace App\Models;

use App\Models\Concerns\BindsNumericIds;
use App\Models\Concerns\TransfersBetweenBands;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

class Media extends Model
{
    use BindsNumericIds, HasFactory, TransfersBetweenBands;

    // Eloquent would otherwise pluralise to "medias".
    protected $table = 'media';

    protected static function booted(): void
    {
        // Drop pivot rows so deleted media leaves no orphan collection entries.
        static::deleting(fn (Media $media) => $media->collections()->detach());
    }

    /**
     * Every bucket object this item owns: the original plus its derived
     * playback rendition and thumbnail.
     *
     * @return list<string>
     */
    public function storageKeys(): array
    {
        return array_values(array_filter([$this->s3_key, $this->playback_key, $this->thumb_key]));
    }

    /**
     * MIME types accepted for upload. Images and the web-playable video
     * containers; the allowlist is the single source of truth for both the
     * upload-URL and store requests.
     */
    public const ALLOWED_MIMES = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/gif',
        'video/mp4',
        'video/quicktime',
        'video/webm',
        'video/x-matroska',
    ];

    protected $fillable = [
        'band_id',
        'user_id',
        'event_id',
        'event_invite_id',
        'contributor_name',
        's3_key',
        'playback_key',
        'original_name',
        'mime',
        'size',
        'kind',
        'width',
        'height',
        'duration',
        'rotation',
        'thumb_key',
        'share_token',
    ];

    protected $casts = [
        'size' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
        'duration' => 'integer',
        'rotation' => 'integer',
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

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** The contribution link this was uploaded through, if anonymous; null for owner uploads. */
    public function invite(): BelongsTo
    {
        return $this->belongsTo(EventInvite::class, 'event_invite_id');
    }

    /** Collections this media has been curated into (many-to-many, cross-event). */
    public function collections(): MorphToMany
    {
        return $this->morphToMany(Collection::class, 'collectable', 'collectables');
    }

    /** The storage key to stream for playback: the web rendition when ready, else the original. */
    public function playbackKey(): string
    {
        return $this->playback_key ?? $this->s3_key;
    }

    /** The MIME type served for playback — always mp4 once a rendition exists. */
    public function playbackMime(): ?string
    {
        return $this->playback_key ? 'video/mp4' : $this->mime;
    }

    /** Classify an upload as 'image' or 'video' from its MIME type. */
    public static function kindForMime(string $mime): ?string
    {
        return match (true) {
            str_starts_with($mime, 'image/') => 'image',
            str_starts_with($mime, 'video/') => 'video',
            default => null,
        };
    }

    /** The canonical file extension for an allowed MIME type. */
    public static function extensionForMime(string $mime): string
    {
        return match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            'video/mp4' => 'mp4',
            'video/quicktime' => 'mov',
            'video/webm' => 'webm',
            'video/x-matroska' => 'mkv',
            default => 'bin',
        };
    }
}
