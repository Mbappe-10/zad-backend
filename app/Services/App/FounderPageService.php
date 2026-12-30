<?php

namespace App\Services\App;

use App\Models\Store;
use App\Support\StorefrontShapes;
use Cloudinary\Cloudinary;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * «صفحة المؤسس»: the person behind a brand — photo, story and social accounts — beside the store.
 * Products, prices and the store link always come from the store itself. No phone number or outside
 * order link is shown: orders stay inside Zad Sync.
 */
class FounderPageService
{
    public const SHAPES = ['studio' => 'الاستوديو', 'cover' => 'الغلاف', 'arch' => 'القوس'];

    public const ACCOUNTS = [
        'tiktok' => ['host' => 'tiktok.com', 'url' => 'https://www.tiktok.com/@'],
        'instagram' => ['host' => 'instagram.com', 'url' => 'https://www.instagram.com/'],
        'snapchat' => ['host' => 'snapchat.com', 'url' => 'https://www.snapchat.com/add/'],
    ];

    public const BRAND_COLOR = 'brand';

    public const STORY_MAX = 600;

    public function __construct(
        private readonly FeatureRollout $rollout,
        private readonly FamilyStorefrontService $storefront,
    ) {}

    public function available(Store $store): bool
    {
        return $this->rollout->on('founder_page', $store);
    }

    /** Gold stores, and any store the owner gave it to as a gift. */
    public function allowed(Store $store, ?array $entitlement = null): bool
    {
        $entitlement ??= $this->storefront->catalogEntitlement($store->productiveFamily);

        return $this->available($store)
            && (($entitlement['plan'] ?? 'free') === 'gold' || (bool) $store->founder_page_granted_until?->isFuture());
    }

    /** What a customer sees, or null when the store has no founder page to show. */
    public function publicPage(Store $store, ?array $entitlement = null): ?array
    {
        $page = $this->saved($store);
        if (empty($page['enabled']) || ! empty($page['blocked']) || empty($page['photo_path']) || empty($page['name'])
            || ! $this->allowed($store, $entitlement)) {
            return null;
        }

        return $this->payload($page);
    }

    /** The page as the store saved it, for its own editor and for the dashboard. */
    public function payload(array $page): array
    {
        $links = [];
        foreach (self::ACCOUNTS as $key => $account) {
            if (! empty($page[$key])) {
                $links[$key] = $account['url'].$page[$key];
            }
        }

        return [
            'name' => $page['name'] ?? null,
            'title' => $page['title'] ?? null,
            'story' => $page['story'] ?? null,
            'shape' => isset(self::SHAPES[$page['shape'] ?? '']) ? $page['shape'] : 'studio',
            'color' => $this->palette($page),
            'photo_url' => $this->url($page['photo_path'] ?? null),
            'cutout' => (bool) ($page['cutout'] ?? false),
            'links' => $links === [] ? null : $links,
        ];
    }

    public function saved(Store $store): array
    {
        return is_array($store->founder_page) ? $store->founder_page : [];
    }

    /** An account name from what people paste: «@sobo», «sobo» or the full link. Null when it is not one. */
    public static function handle(string $key, string $value): ?string
    {
        $value = trim($value);
        if (preg_match('~^(?:https?://)?(?:[a-z0-9-]+\.)*'.preg_quote(self::ACCOUNTS[$key]['host'], '~').'/(?:add/)?@?([^/?#]+)~i', $value, $m)) {
            $value = $m[1];
        }
        $value = ltrim($value, '@');

        // Digits alone would be a phone number.
        return preg_match('/^(?=.*[A-Za-z_])[A-Za-z0-9._-]{2,40}$/', $value) ? $value : null;
    }

    /** True when the text carries a phone number, a link or a way to order outside Zad Sync. */
    public static function leaks(string $text): bool
    {
        return substr_count(app(CustomRequestService::class)->mask($text), '••••') > substr_count($text, '••••');
    }

    public static function colorsApart(string $main, string $accent): bool
    {
        [$a, $b] = [self::light($main), self::light($accent)];

        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05) >= 2;
    }

    private function palette(array $page): array
    {
        $id = $page['color'] ?? null;
        if ($id === self::BRAND_COLOR && ! empty($page['main']) && ! empty($page['accent'])) {
            $dark = self::light($page['main']) < 0.35;
            $ink = $dark ? '#FFFFFF' : '#1A1114';

            return ['id' => $id, 'bg' => $page['main'], 'surf' => self::mix($page['main'], $dark ? '#000000' : '#FFFFFF', $dark ? 0.3 : 0.45),
                'ink' => $ink, 'mut' => self::mix($ink, $page['main'], 0.22), 'accent' => $page['accent'],
                'accent2' => self::mix($page['accent'], '#FFFFFF', 0.3), 'line' => self::mix($page['main'], $ink, 0.18)];
        }
        $id = StorefrontShapes::isColor($id) ? $id : 'gold_on_black';
        $color = StorefrontShapes::COLORS[$id];
        unset($color['name']);

        return ['id' => $id, ...$color];
    }

    /** Uploads the prepared photo and returns its address. */
    public function upload(string $bytes): string
    {
        $url = trim((string) config('filesystems.disks.public.cloudinary_url'));
        abort_if($url === '', 503, 'رفع الصور غير متاح حالياً.');
        $prefix = trim((string) config('filesystems.disks.public.cloudinary_prefix', 'zad-sync'), '/');
        $file = tempnam(sys_get_temp_dir(), 'founder');
        try {
            file_put_contents($file, $bytes);
            $result = (new Cloudinary($url))->uploadApi()->upload($file, [
                'folder' => $prefix.'/stores/founder', 'resource_type' => 'image', 'unique_filename' => true, 'overwrite' => false,
            ]);
        } finally {
            @unlink($file);
        }
        $path = trim((string) ($result['secure_url'] ?? ''));
        abort_if($path === '', 503, 'تعذر رفع الصورة.');

        return $path;
    }

    private function url(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        return Str::startsWith($path, ['https://', 'http://']) ? $path : Storage::disk('public')->url($path);
    }

    /** @return array{int, int, int} */
    private static function rgb(string $hex): array
    {
        return [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
    }

    private static function light(string $hex): float
    {
        $c = array_map(fn (int $v): float => ($v /= 255) <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, self::rgb($hex));

        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    }

    private static function mix(string $from, string $to, float $share): string
    {
        [$a, $b] = [self::rgb($from), self::rgb($to)];

        return sprintf('#%02X%02X%02X', ...array_map(fn (int $x, int $y): int => (int) round($x + ($y - $x) * $share), $a, $b));
    }
}
