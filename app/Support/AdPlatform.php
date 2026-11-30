<?php

namespace App\Support;

/**
 * Maps the free-text `source` on a visit (utm_source, ?source=) to one of the ad
 * platforms the campaign analytics page groups by.
 */
final class AdPlatform
{
    public const PLATFORMS = ['tiktok', 'snapchat', 'meta', 'google', 'bio', 'other'];

    private const ALIASES = [
        'tiktok' => 'tiktok', 'tt' => 'tiktok', 'tiktok_ads' => 'tiktok',
        'snap' => 'snapchat', 'snapchat' => 'snapchat', 'sc' => 'snapchat',
        'meta' => 'meta', 'facebook' => 'meta', 'fb' => 'meta', 'instagram' => 'meta', 'ig' => 'meta', 'insta' => 'meta',
        'google' => 'google', 'gads' => 'google', 'google_ads' => 'google', 'adwords' => 'google', 'youtube' => 'google', 'yt' => 'google',
        'bio' => 'bio', 'bio_tajer' => 'bio', 'linktree' => 'bio', 'whatsapp' => 'bio', 'wa' => 'bio',
    ];

    public static function fromSource(?string $source): string
    {
        $key = strtolower(trim((string) $source));

        return self::ALIASES[$key] ?? 'other';
    }

    /** Ad platforms only (not bio / other). */
    public static function isAdPlatform(?string $platform): bool
    {
        return in_array($platform, ['tiktok', 'snapchat', 'meta', 'google'], true);
    }

    /** @return array<int, string> every source spelling that belongs to the platform */
    public static function sourcesFor(string $platform): array
    {
        return array_keys(array_filter(self::ALIASES, fn (string $p): bool => $p === $platform));
    }
}
