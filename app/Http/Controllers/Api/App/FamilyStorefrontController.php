<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\AppProfile;
use App\Models\FamilyStorePlan;
use App\Models\Product;
use App\Models\Store;
use App\Services\App\FamilyStorefrontService;
use App\Services\App\FamilyStorePurchaseService;
use Cloudinary\Cloudinary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class FamilyStorefrontController extends Controller
{
    public function __construct(
        private readonly FamilyStorefrontService $storefront,
        private readonly FamilyStorePurchaseService $purchases,
    ) {}

    public function plans(Request $request): JsonResponse
    {
        $this->familyStore($request);
        $control = \App\Models\PlatformControl::cachedValues()['family_subscriptions'] ?? [];

        return response()->json([
            'enabled' => (bool) ($control['enabled'] ?? false),
            'purchasing_enabled' => $this->purchases->purchasingEnabled(),
            'purchase_available' => $this->purchases->available(),
            'web_purchase_available' => $this->purchases->available()
                && app(\App\Services\App\MoyasarModeResolver::class)->currentMode() === 'live',
            'plans' => FamilyStorePlan::query()->whereIn('code', ['free', 'silver', 'gold'])->where('is_visible', true)->orderBy('sort_order')->get(),
        ]);
    }

    public function show(Request $request): JsonResponse
    {
        $store = $this->familyStore($request);
        $entitlement = $this->storefront->entitlement($store->productiveFamily);

        return response()->json([
            'entitlement' => $entitlement,
            'store' => $this->storefront->publicStore($store),
            'draft_design' => $store->storefront_design ?? [],
            'logo_changes_used' => $store->family_logo_changes,
            'shape_catalog' => \App\Support\StorefrontShapes::shapeList(),
            'color_catalog' => \App\Support\StorefrontShapes::colorList(),
            'tax' => app(\App\Services\App\StoreTaxService::class)->payload($store),
            'products' => Product::query()->where('store_id', $store->id)->where('status', 'active')
                ->get(['id', 'name_ar', 'description_ar', 'price', 'images', 'is_available'])
                ->map(fn (Product $product): array => [
                    ...$product->only(['id', 'name_ar', 'description_ar', 'price', 'is_available']),
                    'images' => $images = $this->productImages($product->images),
                    'image_url' => $images[0] ?? null,
                ]),
        ]);
    }

    /** Light plan status for the family dashboard: plan, end time and usage. */
    public function status(Request $request): JsonResponse
    {
        $store = $this->familyStore($request);
        $entitlement = $this->storefront->catalogEntitlement($store->productiveFamily);
        $capabilities = $entitlement['capabilities'] ?? [];
        $products = Product::query()->where('store_id', $store->id);
        $limit = $this->storefront->productLimit($store, (int) app(\App\Services\App\PlatformOperationGate::class)
            ->number('products_categories', 'maximumProductsPerStore', 10));

        return response()->json(['data' => [
            'plan' => $entitlement['plan'] ?? 'free',
            'source' => $entitlement['source'] ?? 'free',
            'starts_at' => $entitlement['starts_at'] ?? null,
            'ends_at' => $entitlement['ends_at'] ?? null,
            'server_time' => now()->toISOString(),
            'capabilities' => $capabilities,
            'products' => ['count' => (clone $products)->onlineVisible()->count(), 'limit' => $limit],
            'featured' => [
                'count' => \Illuminate\Support\Facades\Schema::hasColumn('products', 'is_featured') ? (clone $products)->where('is_featured', true)->count() : 0,
                'limit' => is_numeric($capabilities['featured_products'] ?? null) ? (int) $capabilities['featured_products'] : 0,
            ],
        ]]);
    }

    public function update(Request $request): JsonResponse
    {
        $store = $this->familyStore($request);
        $data = $request->validate([
            'description_ar' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'name_ar' => ['sometimes', 'string', 'min:2', 'max:100'],
            'theme' => ['sometimes', 'string', 'in:default,warm,modern,minimal'],
            'accent_color' => ['sometimes', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'font' => ['sometimes', 'string', 'in:system,cairo,tajawal,zad'],
            'product_card' => ['sometimes', 'string', 'in:standard,compact,editorial'],
            'shape' => ['sometimes', 'nullable', 'string', 'max:40'],
            'color' => ['sometimes', 'nullable', 'string', 'max:40'],
            'tax' => ['sometimes', 'array'],
            ...app(\App\Services\App\StoreTaxService::class)->rules('tax.'),
        ], ['tax.vat_number.regex' => 'الرقم الضريبي ١٥ رقم، يبدأ بـ 3 وينتهي بـ 3.']);

        DB::transaction(function () use ($store, $data): void {
            $store = Store::query()->whereKey($store->id)->lockForUpdate()->firstOrFail();
            $entitlement = $this->storefront->entitlement($store->productiveFamily);
            $abilities = $entitlement['capabilities'];
            $map = ['theme' => 'themes', 'accent_color' => 'themes', 'font' => 'fonts', 'product_card' => 'product_cards'];
            foreach ($map as $field => $ability) {
                abort_if(array_key_exists($field, $data) && empty($abilities[$ability]), 403, 'هذه الميزة تتطلب ترقية باقة المتجر.');
            }
            if (array_key_exists('shape', $data)) {
                abort_if($data['shape'] !== null && ! \App\Support\StorefrontShapes::isShape($data['shape']), 422, 'الشكل غير معروف.');
                abort_if($data['shape'] !== null && ! in_array($entitlement['plan'], \App\Support\StorefrontShapes::SHAPES[$data['shape']]['plans'], true), 403, 'هذا الشكل غير متاح في باقتك.');
            }
            if (array_key_exists('color', $data)) {
                abort_if($data['color'] !== null && ! \App\Support\StorefrontShapes::isColor($data['color']), 422, 'اللون غير معروف.');
                abort_if($data['color'] !== null && empty($abilities['themes']), 403, 'هذه الميزة تتطلب ترقية باقة المتجر.');
            }
            $changes = array_intersect_key($data, $map);
            foreach (['shape', 'color'] as $field) {
                if (array_key_exists($field, $data)) {
                    $changes[$field] = $data[$field];
                }
            }
            if ($changes) {
                $store->storefront_design = array_replace($store->storefront_design ?? [], $changes);
            }
            if (array_key_exists('description_ar', $data)) {
                $store->description_ar = $data['description_ar'];
            }
            if (isset($data['name_ar']) && $data['name_ar'] !== $store->name_ar) {
                abort_if(empty($abilities['rename_store']), 403, 'تغيير اسم المتجر متاح في الباقة الذهبية.');
                abort_if($store->family_name_changed_at?->gt(now()->subDays(30)), 422, 'يمكن تغيير الاسم مرة كل 30 يوماً.');
                $store->name_ar = trim($data['name_ar']);
                $store->family_name_changed_at = now();
            }
            $store->save();
            if (array_key_exists('tax', $data)) {
                app(\App\Services\App\StoreTaxService::class)->save($store, $data['tax']['trade_name'] ?? null, $data['tax']['vat_number'] ?? null);
            }
        });

        return $this->show($request);
    }

    public function upload(Request $request, string $kind): JsonResponse
    {
        abort_unless(in_array($kind, ['logo', 'banner'], true), 404);
        $store = $this->familyStore($request);
        $request->validate(['image' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:5120']]);
        $path = null;
        try {
            DB::transaction(function () use ($store, $request, $kind, &$path): void {
                $store = Store::query()->whereKey($store->id)->lockForUpdate()->firstOrFail();
                $abilities = $this->storefront->entitlement($store->productiveFamily)['capabilities'];
                abort_if($kind === 'banner' && empty($abilities['banner']), 403, 'البنر يتطلب ترقية باقة المتجر.');
                abort_if($kind === 'logo' && $this->storefront->entitlement($store->productiveFamily)['plan'] === 'free' && $store->family_logo_changes >= 1, 403, 'تم استخدام تغيير الشعار المجاني.');
                $cloudinaryUrl = trim((string) config('filesystems.disks.public.cloudinary_url'));
                abort_if($cloudinaryUrl === '', 503, 'رفع صور المتجر غير متاح حالياً.');
                $prefix = trim((string) config('filesystems.disks.public.cloudinary_prefix', 'zad-sync'), '/');
                $result = (new Cloudinary($cloudinaryUrl))->uploadApi()->upload($request->file('image')->getRealPath(), [
                    'folder' => $prefix.'/stores/'.$kind,
                    'resource_type' => 'image',
                    'unique_filename' => true,
                    'overwrite' => false,
                ]);
                $path = trim((string) ($result['secure_url'] ?? ''));
                abort_if($path === '', 503, 'تعذر رفع الصورة.');
                if ($kind === 'logo') {
                    $store->logo_path = $path;
                    $store->family_logo_changes++;
                } else {
                    $store->cover_path = $path;
                }
                $store->save();
            });
        } catch (Throwable $e) {
            if ($path) {
                // A database failure after uploading must not make an orphaned image public.
                try { Storage::disk('public')->delete($path); } catch (Throwable) {}
            }
            throw $e;
        }

        return $this->show($request);
    }

    /** @return list<string> Absolute image URLs, so the app preview never shows a blank card. */
    private function productImages(mixed $images): array
    {
        if (is_string($images)) {
            $decoded = json_decode($images, true);
            $images = is_array($decoded) ? $decoded : [$images];
        }

        return collect(is_array($images) ? $images : [])
            ->filter(fn (mixed $path): bool => is_string($path) && trim($path) !== '')
            ->map(fn (string $path): string => str_starts_with($path, 'http://') || str_starts_with($path, 'https://')
                ? $path
                : Storage::disk('public')->url(ltrim($path, '/')))
            ->values()
            ->all();
    }

    private function familyStore(Request $request): Store
    {
        $profile = AppProfile::query()->where('user_id', $request->user()->id)->first();
        abort_unless($profile && in_array('productive_family', $profile->roles ?? [], true) && $profile->productive_family_id, 403, 'حساب أسرة منتجة مطلوب.');

        return Store::query()->with('productiveFamily')->where('productive_family_id', $profile->productive_family_id)->firstOrFail();
    }
}
