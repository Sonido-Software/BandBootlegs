<?php

namespace App\Support;

/**
 * The exact shapes of the object keys the app mints for direct uploads. The
 * upload endpoints authorise by key alone (no row exists yet), so a prefix
 * check isn't enough: Flysystem resolves `..`, and `media/events/5/../../bands/2/x`
 * would pass a starts-with test yet land in another band. Matching the whole
 * minted shape (prefix + ULID + known suffix) rules that out.
 */
final class UploadKey
{
    /** Crockford base32, as Str::ulid() renders it. */
    private const ULID = '[0-9A-HJKMNP-TV-Z]{26}';

    /** A band's photo/video upload: media/bands/{band}/{ulid}.{ext} */
    public static function media(int $bandId): string
    {
        return '#^media/bands/'.$bandId.'/'.self::ULID.'\.[a-z0-9]+$#';
    }

    /** An anonymous event contribution: media/events/{event}/contrib/{ulid}.{ext} */
    public static function contrib(int $eventId): string
    {
        return '#^media/events/'.$eventId.'/contrib/'.self::ULID.'\.[a-z0-9]+$#';
    }

    /** A track channel's Opus or peaks object: bands/{band}/{ulid}/chNN.(webm|peaks.json) */
    public static function channel(int $bandId): string
    {
        return '#^bands/'.$bandId.'/'.self::ULID.'/ch[0-9]{2,}\.(webm|peaks\.json)$#';
    }

    public static function matches(string $pattern, string $key): bool
    {
        return preg_match($pattern, $key) === 1;
    }
}
