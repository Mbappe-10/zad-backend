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
 * «يتجهز الحين»: a gold store attaches a short clip to a product.
 *
 * On Cloudinary the clip is stored already cut to 3 seconds, without sound and
 * compressed (an incoming transformation), so a reel costs about 150 KB instead
 * of the phone's original file. Other disks (local, tests) keep the upload as is
 * and the player stops at 3 seconds.
 */
class ProductVideoService
{
    public const SECONDS = 3;

    public const MAX_UPLOAD_KB = 20480;

    private static ?bool $available = null;

    public static function available(): bool
    {
        return self::$available ??= Schema::hasColumn('products', 'video_url');
    }

    /** Uploads the clip as a draft: the family watches the 3-second result, then «اعتماد» publishes it. */
    public function attach(Product $product, UploadedFile $file, bool $publish = false): Product
    {
        $this->remove($product, false);

        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'mp4');
        if (! in_array($extension, ['mp4', 'mov', 'm4v', 'webm'], true)) {
            $extension = 'mp4';
        }
        $path = 'product-videos/'.$product->store_id.'/'.Str::uuid()->toString().'.'.$extension;

        $url = $this->usesCloudinary()
            ? $this->uploadToCloudinary($file, $path)
            : $this->storeLocally($file, $path);

        $product->forceFill([
            'video_path' => $path,
            'video_url' => $url,
            'video_published_at' => $publish ? now() : null,
        ])->save();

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
            $product->forceFill(['video_path' => null, 'video_url' => null, 'video_published_at' => null])->save();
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

        return $head.$marker.'so_0,du_'.self::SECONDS.',w_480,c_limit,q_auto:eco,ac_none,vc_auto/'.$tail;
    }

    private function usesCloudinary(): bool
    {
        return config('filesystems.disks.public.driver') === 'cloudinary'
            && trim((string) config('filesystems.disks.public.cloudinary_url')) !== '';
    }

    private function uploadToCloudinary(UploadedFile $file, string $path): string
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
                    // Stored already cut: first 3 seconds, no audio, 480px, compressed.
                    'transformation' => [[
                        'start_offset' => 0,
                        'duration' => self::SECONDS,
                        'width' => 480,
                        'crop' => 'limit',
                        'quality' => 'auto:eco',
                        'audio_codec' => 'none',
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
