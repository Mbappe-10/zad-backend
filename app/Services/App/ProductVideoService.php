<?php

namespace App\Services\App;

use App\Models\Product;
use Cloudinary\Cloudinary;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * A short clip of a product. Three places add one:
 * - a family, for «يتجهز الحين» in the market, on as many products as its plan allows;
 * - the platform from the dashboard, for any family's product, also in «يتجهز الحين»;
 * - a standalone cashier, for its own menu screens only (its products are never in the market).
 *
 * On Cloudinary the clip is stored already cut to 4 seconds and
 * compressed, with its sound (every player starts muted) (an incoming transformation), not the phone's original file. Other
 * disks (local, tests) keep the upload as is and the player stops at 4 seconds.
 */
class ProductVideoService
{
    public const SECONDS = 4;

    /** Wide enough for a shop's menu screen, still light on a phone. */
    public const WIDTH = 720;

    public const PLATFORM = 'platform';

    /** Products with a clip, by the family's plan. The platform's own clips do not count. */
    public const LIMITS = ['gold' => 4, 'silver' => 2, 'free' => 1];

    /** A standalone cashier (Cashier Pro), on its menu screens. */
    public const CASHIER_LIMIT = 4;

    public const MAX_UPLOAD_KB = 20480;

    private static ?bool $available = null;

    public static function available(): bool
    {
        return self::$available ??= Schema::hasColumn('products', 'video_url');
    }

    private static function hasSound(): bool
    {
        static $has = null;

        return $has ??= Schema::hasColumn('products', 'video_sound');
    }

    private static function hasSource(): bool
    {
        static $has = null;

        return $has ??= Schema::hasColumn('products', 'video_source');
    }

    public static function planLimit(string $plan): int
    {
        return self::LIMITS[$plan] ?? self::LIMITS['free'];
    }

    /** The store's own products that have a clip (drafts too), without [$except] and the platform's clips. */
    public function used(int $storeId, ?int $except = null): int
    {
        return Product::query()->where('store_id', $storeId)->whereNull('deleted_at')
            ->whereNotNull('video_url')->where('video_url', '<>', '')
            ->when($except, fn ($q) => $q->whereKeyNot($except))
            ->when(self::hasSource(), fn ($q) => $q->where(fn ($w) => $w->whereNull('video_source')->orWhere('video_source', '<>', self::PLATFORM)))
            ->count();
    }

    /**
     * Which clips the market plays now: every clip the platform added, and each store's newest ones up to its
     * plan's limit (a store that moved to a smaller plan keeps its files; only the extra clips stop showing).
     *
     * @param  array<int, array<string, mixed>>  $entries  products with tier, store_id, video_published_at, _video_source
     * @return array<int, true> product ids
     */
    public static function marketIds(array $entries): array
    {
        $live = collect($entries)->filter(fn ($e) => ! empty($e['video_url']) && ! empty($e['video_published_at']));
        [$platform, $own] = $live->partition(fn ($e) => ($e['_video_source'] ?? null) === self::PLATFORM);

        return $own->groupBy('store_id')
            ->flatMap(fn ($rows) => $rows->sortByDesc('video_published_at')->take(self::planLimit((string) $rows->first()['tier'])))
            ->merge($platform)->mapWithKeys(fn ($e) => [(int) $e['id'] => true])->all();
    }

    /** @return array<int, string> the clip's columns for the market's list */
    public static function marketColumns(): array
    {
        return self::available()
            ? ['products.video_url', 'products.video_published_at', ...(self::hasSource() ? ['products.video_source'] : []),
                ...(self::hasSound() ? ['products.video_sound'] : [])]
            : [];
    }

    /** Uploads the clip as a draft: the family watches the 4-second result, then «اعتماد» publishes it. */
    public function attach(Product $product, UploadedFile $file, bool $publish = false, ?string $source = null): Product
    {
        $this->remove($product, false);

        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'mp4');
        if (! in_array($extension, ['mp4', 'mov', 'm4v', 'webm'], true)) {
            $extension = 'mp4';
        }
        $path = 'product-videos/'.$product->store_id.'/'.Str::uuid()->toString().'.'.$extension;

        $sound = true;
        $url = $this->usesCloudinary()
            ? $this->uploadToCloudinary($file, $path, $sound)
            : $this->storeLocally($file, $path);

        $product->forceFill([
            'video_path' => $path,
            'video_url' => $url,
            'video_published_at' => $publish ? now() : null,
        ] + (self::hasSource() ? ['video_source' => $source] : [])
            + (self::hasSound() ? ['video_sound' => $sound] : []))->save();

        return $product->fresh();
    }

    public function publish(Product $product): Product
    {
        if (! is_string($product->video_url) || $product->video_url === '') {
            throw new RuntimeException('ارفع المقطع أولاً.');
        }
        $product->forceFill(['video_published_at' => now()])->save();

        return $product->fresh();
    }

    public function remove(Product $product, bool $save = true): void
    {
        $path = $product->video_path;
        if (is_string($path) && $path !== '') {
            try {
                Storage::disk('public')->delete($path);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
        if ($save) {
            $product->forceFill(['video_path' => null, 'video_url' => null, 'video_published_at' => null]
                + (self::hasSource() ? ['video_source' => null] : [])
                + (self::hasSound() ? ['video_sound' => null] : []))->save();
        }
    }

    /** The URL the app plays: Cloudinary trims/compresses on delivery too, for clips stored before the cut. */
    public static function deliveryUrl(?string $url): ?string
    {
        if (! is_string($url) || trim($url) === '') {
            return null;
        }
        $marker = '/video/upload/';
        if (! str_contains($url, 'res.cloudinary.com') || ! str_contains($url, $marker)) {
            return $url;
        }
        [$head, $tail] = explode($marker, $url, 2);
        if (str_starts_with($tail, 'so_0,du_')) {
            return $url;
        }
        $tail = preg_replace('/\.(mov|m4v|webm|mp4)$/i', '.mp4', $tail) ?? $tail;

        return $head.$marker.'so_0,du_'.self::SECONDS.',w_'.self::WIDTH.',c_limit,q_auto:good,ac_aac,vc_auto/'.$tail;
    }

    private function usesCloudinary(): bool
    {
        return config('filesystems.disks.public.driver') === 'cloudinary'
            && trim((string) config('filesystems.disks.public.cloudinary_url')) !== '';
    }

    private function uploadToCloudinary(UploadedFile $file, string $path, ?bool &$sound = null): string
    {
        $prefix = trim((string) config('filesystems.disks.public.cloudinary_prefix', 'zad-sync'), '/');
        $publicId = ($prefix === '' ? '' : $prefix.'/').preg_replace('/\.[^.\/]+$/', '', $path);

        try {
            $result = (new Cloudinary((string) config('filesystems.disks.public.cloudinary_url')))
                ->uploadApi()
                ->upload($file->getRealPath(), [
                    'public_id' => $publicId,
                    'resource_type' => 'video',
                    'overwrite' => true,
                    // Stored already cut: the first seconds, compressed, with the sound.
                    'transformation' => [[
                        'start_offset' => 0,
                        'duration' => self::SECONDS,
                        'width' => self::WIDTH,
                        'crop' => 'limit',
                        'quality' => 'auto:good',
                        'audio_codec' => 'aac',
                        'video_codec' => 'h264',
                        'format' => 'mp4',
                    ]],
                ]);
        } catch (Throwable $exception) {
            report($exception);
            throw new RuntimeException('تعذر رفع المقطع الحين. جرّب مقطع أقصر أو أعد المحاولة.', previous: $exception);
        }

        $url = $result['secure_url'] ?? $result['url'] ?? null;
        if (! is_string($url) || $url === '') {
            throw new RuntimeException('تعذر رفع المقطع الحين. أعد المحاولة.');
        }
        // «audio» describes the clip's sound track, and is empty when it has none.
        $sound = ! isset($result['audio']) || ! empty($result['audio']);

        return $url;
    }

    private function storeLocally(UploadedFile $file, string $path): string
    {
        $directory = dirname($path);
        $name = basename($path);
        $stored = Storage::disk('public')->putFileAs($directory, $file, $name);
        if (! is_string($stored) || $stored === '') {
            throw new RuntimeException('تعذر حفظ المقطع.');
        }

        return Storage::disk('public')->url($stored);
    }
}
