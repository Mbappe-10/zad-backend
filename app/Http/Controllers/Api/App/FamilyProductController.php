<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\AppProfile;
use App\Models\Product;
use App\Models\Store;
use App\Services\Image\ProductImageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class FamilyProductController extends Controller
{
    private const PRODUCT_LIMIT = 10;

    public function __construct(
        private readonly ProductImageService $images,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $store = $this->familyStore($request);

        $products = Product::query()
            ->where('store_id', $store->id)
            ->latest()
            ->get()
            ->map(
                fn (Product $product): array => $this->payload($product),
            )
            ->values();

        return response()->json([
            'data' => $products,
            'meta' => [
                // Online products count toward the plan; cashier-only ones do not.
                'count' => $products->where('cashier_only', false)->count(),
                'cashier_only_count' => $products->where('cashier_only', true)->count(),
                // 0 = unlimited. The family's plan decides; the platform limit is the fallback.
                'limit' => $limit = $this->productLimit($store),
                'unlimited' => $limit === 0,
                'plan' => app(\App\Services\App\FamilyStorefrontService::class)->catalogEntitlement($store->productiveFamily)['plan'],
                'featured_limit' => $this->featuredLimit($store),
                'featured_count' => $products->where('is_featured', true)->count(),
                // A short clip on some products, as many as the plan allows: a family's in «يتجهز الحين»,
                // a standalone cashier's on its menu screens.
                'videos_enabled' => \App\Services\App\ProductVideoService::available() && $this->videoLimit($store) > 0,
                'video_limit' => $this->videoLimit($store),
                'video_count' => \App\Services\App\ProductVideoService::available() ? app(\App\Services\App\ProductVideoService::class)->used($store->id) : 0,
                'video_place' => \App\Services\App\CashierAccountService::isCashierOnly($store) ? 'menu' : 'market',
                'video_seconds' => \App\Services\App\ProductVideoService::SECONDS,
            ],
        ]);
    }

    private function videoPublished(\App\Models\Store $store): string
    {
        return \App\Services\App\CashierAccountService::isCashierOnly($store)
            ? 'تم اعتماد المقطع، ويظهر في شاشات المنيو خلال دقيقة.' : 'تم اعتماد المقطع، ويظهر الحين في «يتجهز الحين».';
    }

    /** How many products may have a clip. A partner's store keeps its earlier rule (gold only). */
    private function videoLimit(\App\Models\Store $store): int
    {
        if (\App\Services\App\CashierAccountService::isCashierOnly($store)) {
            return (app(\App\Services\App\CashierZadService::class)->entitlement($store->productiveFamily)['tier'] ?? null) === 'pro'
                ? \App\Services\App\ProductVideoService::CASHIER_LIMIT : 0;
        }
        $plan = (string) app(\App\Services\App\FamilyStorefrontService::class)->catalogEntitlement($store->productiveFamily)['plan'];
        if ($plan !== 'gold' && \App\Services\App\CashierReviewService::partnerShop($store)) {
            return 0;
        }

        return \App\Services\App\ProductVideoService::planLimit($plan);
    }

    /** Refuses a clip on one more product than the plan allows; changing an existing one is always fine. */
    private function checkVideoLimit(\App\Models\Store $store, Product $product): void
    {
        $limit = $this->videoLimit($store);
        $standalone = \App\Services\App\CashierAccountService::isCashierOnly($store);
        abort_if($limit === 0, 403, $standalone
            ? 'مقاطع المنتجات ضمن كاشير زاد برو. جدّد اشتراكك وارفع المقطع.' : 'مقاطع المنتجات متاحة في الباقة الذهبية.');
        if (app(\App\Services\App\ProductVideoService::class)->used($store->id, $product->id) < $limit) {
            return;
        }
        $products = match ($limit) { 1 => 'منتج واحد', 2 => 'منتجين', default => $limit.' منتجات' };
        abort(403, ($standalone ? 'اشتراكك يسمح' : 'باقتك تسمح')." بمقطع على {$products}. احذف مقطع منتج ثاني".($standalone || $limit >= 4 ? '.' : '، أو رقِّ باقتك.'));
    }

    /** Gold dishes shown first to customers, up to the plan's featured_products. */
    public function featured(Request $request, Product $product): JsonResponse
    {
        $this->ensureOwns($request, $product);
        $data = $request->validate(['is_featured' => ['required', 'boolean']]);
        $store = $this->familyStore($request);
        $limit = $this->featuredLimit($store);
        abort_if($data['is_featured'] && $limit === 0, 403, 'المنتجات المميزة متاحة في الباقة الذهبية.');
        if ($data['is_featured'] && ! $product->is_featured) {
            $count = Product::query()->where('store_id', $store->id)->where('is_featured', true)->count();
            abort_if($count >= $limit, 422, "تقدر تميّز {$limit} منتجات بحد أقصى. ألغِ تمييز منتج أولاً.");
        }
        $product->forceFill(['is_featured' => (bool) $data['is_featured']])->save();

        return response()->json([
            'message' => $product->is_featured ? 'صار المنتج مميزاً ويظهر أولاً لعملائك.' : 'تم إلغاء تمييز المنتج.',
            'data' => $this->payload($product->fresh()),
        ]);
    }

    /** «إضافة فيديو» → preview in the app → «اعتماد» uploads it here and it goes live. Gold stores only. */
    public function uploadVideo(Request $request, Product $product): JsonResponse
    {
        $this->ensureOwns($request, $product);
        $store = $this->familyStore($request);
        abort_unless(\App\Services\App\ProductVideoService::available(), 503, 'رفع المقاطع غير متاح حالياً.');
        $data = $request->validate([
            'video' => ['required', 'file', 'mimetypes:video/mp4,video/quicktime,video/webm,video/x-m4v', 'max:'.\App\Services\App\ProductVideoService::MAX_UPLOAD_KB],
        ], [
            'video.max' => 'المقطع كبير. اختر مقطع أقصر (أقل من 20 ميجا).',
            'video.mimetypes' => 'اختر مقطع فيديو (MP4 أو MOV).',
        ]);

        $this->checkVideoLimit($store, $product);

        try {
            $product = app(\App\Services\App\ProductVideoService::class)->attach($product, $data['video'], $request->boolean('publish'));
        } catch (\RuntimeException $exception) {
            throw ValidationException::withMessages(['video' => [$exception->getMessage()]]);
        }

        return response()->json([
            'message' => $product->video_published_at
                ? $this->videoPublished($store)
                : 'هذي معاينة المقطع كما يشوفه العميل ('.\App\Services\App\ProductVideoService::SECONDS.' ثواني). اضغط «اعتماد» عشان ينشر.',
            'data' => $this->payload($product),
        ]);
    }

    public function publishVideo(Request $request, Product $product): JsonResponse
    {
        $this->ensureOwns($request, $product);
        $store = $this->familyStore($request);
        abort_unless(\App\Services\App\ProductVideoService::available(), 503, 'رفع المقاطع غير متاح حالياً.');
        $this->checkVideoLimit($store, $product);
        try {
            $product = app(\App\Services\App\ProductVideoService::class)->publish($product);
        } catch (\RuntimeException $exception) {
            throw ValidationException::withMessages(['video' => [$exception->getMessage()]]);
        }

        return response()->json(['message' => $this->videoPublished($store), 'data' => $this->payload($product)]);
    }

    public function deleteVideo(Request $request, Product $product): JsonResponse
    {
        $this->ensureOwns($request, $product);
        if (\App\Services\App\ProductVideoService::available()) {
            app(\App\Services\App\ProductVideoService::class)->remove($product);
        }

        return response()->json(['message' => 'تم حذف المقطع.', 'data' => $this->payload($product->fresh())]);
    }

    private function featuredLimit(\App\Models\Store $store): int
    {
        $capabilities = app(\App\Services\App\FamilyStorefrontService::class)->catalogEntitlement($store->productiveFamily)['capabilities'] ?? [];

        return is_numeric($capabilities['featured_products'] ?? null) ? max(0, (int) $capabilities['featured_products']) : 0;
    }

    public function store(Request $request): JsonResponse
    {
        $store = $this->familyStore($request);
        $data = $this->validatedProduct($request);
        // A «كاشير فقط» account has no market store: everything it adds is for the cashier.
        $cashierOnly = ($request->boolean('cashier_only') || \App\Services\App\CashierAccountService::isCashierOnly($store)) && Product::hasCashierColumns();
        if ($cashierOnly) {
            $features = app(\App\Services\App\CashierZadService::class)->entitlement($store->productiveFamily)['features'];
            abort_unless(! empty($features['quick_sale']), 403, 'منتجات الكاشير فقط متاحة مع كاشير زاد.');
        }

        $product = DB::transaction(
            function () use ($store, $data, $cashierOnly): Product {
                DB::table('stores')
                    ->where('id', $store->id)
                    ->lockForUpdate()
                    ->first();

                // The plan limit counts products shown online; cashier-only products have their own limit.
                $productsCount = Product::query()
                    ->where('store_id', $store->id)
                    ->onlineVisible()
                    ->count();
                if ($cashierOnly) {
                    app(\App\Http\Controllers\Api\App\FamilyCashierController::class)->checkCatalogLimits($store, true);
                    $productsCount = 0;
                }

                $gate = app(\App\Services\App\PlatformOperationGate::class);
                abort_unless($gate->enabled('products_categories', 'productsEnabled', true), 423, 'إضافة المنتجات متوقفة مؤقتًا من مركز التحكم.');
                $maxProducts = $this->productLimit($store);
                if ($maxProducts > 0 && $productsCount >= $maxProducts) {
                    throw ValidationException::withMessages([
                        'product' => [
                            "وصلت للحد الأقصى في باقتك ({$maxProducts} منتجات). رقِّ باقتك من «إدارة المتجر ← الباقات» لإضافة منتجات أكثر.",
                        ],
                    ]);
                }

                // A standalone cashier sells only in its own shop: its products need no platform approval.
                $status = ! \App\Services\App\CashierAccountService::isCashierOnly($store)
                    && $gate->enabled('products_categories', 'productApprovalRequired', false) ? 'pending' : 'active';
                $prepMinutes = $data['preparation_minutes'] ?? (int) $gate->number('stores', 'defaultPreparationMinutes', 30);

                $product = Product::query()->create([
                    ...$data,
                    'preparation_minutes' => $prepMinutes,
                    'package_size' => $data['package_size'] ?? 'small',
                    'store_id' => $store->id,
                    'status' => $status,
                ]);
                if ($cashierOnly) {
                    $product->forceFill(['cashier_only' => true])->save();
                }

                return $product;
            },
        );

        return response()->json([
            'message' => 'تمت إضافة المنتج ونشره بنجاح.',
            'data' => $this->payload($product),
        ], 201);
    }

    public function update(
        Request $request,
        Product $product,
    ): JsonResponse {
        $this->ensureOwns($request, $product);

        $data = $this->validatedProduct($request);
        $gate = app(\App\Services\App\PlatformOperationGate::class);
        if (! $gate->enabled('products_categories', 'allowPriceChanges', true)
            && array_key_exists('price', $data)
            && (float) $data['price'] !== (float) $product->price) {
            abort(403, 'تغيير أسعار المنتجات متوقف حاليًا من مركز التحكم.');
        }

        $standalone = \App\Services\App\CashierAccountService::isCashierOnly(\App\Models\Store::query()->find($product->store_id));
        $product->update([
            ...$data,
            'status' => ! $standalone && $gate->enabled('products_categories', 'productApprovalRequired', false) ? 'pending' : 'active',
        ]);

        return response()->json([
            'message' => 'تم تحديث المنتج بنجاح.',
            'data' => $this->payload($product->fresh()),
        ]);
    }

    public function availability(
        Request $request,
        Product $product,
    ): JsonResponse {
        $this->ensureOwns($request, $product);

        $data = $request->validate([
            'is_available' => [
                'required',
                'boolean',
            ],
        ]);

        $product->update([
            'is_available' => (bool) $data['is_available'],
        ]);

        return response()->json([
            'message' => $product->is_available
                ? 'المنتج متاح للعملاء الآن.'
                : 'تم إيقاف المنتج مؤقتًا.',
            'data' => $this->payload($product->fresh()),
        ]);
    }

    public function uploadImage(
        Request $request,
        Product $product,
    ): JsonResponse {
        $this->ensureOwns($request, $product);

        $data = $request->validate([
            'image' => [
                'required',
                'file',
                'mimes:jpg,jpeg,png,webp',
                'max:10240',
            ],
        ]);

        return response()->json([
            'message' => 'تم حفظ صورة المنتج.',
            'data' => $this->images->replace(
                $product,
                $data['image'],
            ),
        ]);
    }

    public function destroy(
        Request $request,
        Product $product,
    ): JsonResponse {
        $this->ensureOwns($request, $product);

        $this->images->deleteProductImage($product);
        $product->delete();

        return response()->json([
            'message' => 'تم حذف المنتج.',
        ]);
    }

    private function validatedProduct(
        Request $request,
    ): array {
        return $request->validate([
            'category_id' => [
                'sometimes', 'nullable', 'integer',
                \Illuminate\Validation\Rule::exists('categories', 'id')->whereNull('deleted_at'),
            ],
            'name_ar' => [
                'required',
                'string',
                'min:2',
                'max:180',
            ],
            'description_ar' => [
                'nullable',
                'string',
                'max:1000',
            ],
            'price' => [
                'required',
                'numeric',
                'min:0.5',
                'max:999999',
            ],
            'compare_at_price' => [
                'nullable',
                'numeric',
                'min:0.5',
                'max:999999',
            ],
            // A standalone cashier has no preparation time or delivery size: they keep their defaults.
            'preparation_minutes' => [
                'sometimes',
                'integer',
                'min:0',
                'max:1440',
            ],
            'package_size' => [
                'sometimes',
                'in:small,medium,large,family',
            ],
            // Calories per serving: required on menus by the Saudi FDA; shown on every menu screen.
            'calories' => [
                'sometimes',
                'nullable',
                'integer',
                'min:0',
                'max:9999',
            ],
            'is_available' => [
                'required',
                'boolean',
            ],
        ]);
    }

    private function productLimit(Store $store): int
    {
        $platform = (int) app(\App\Services\App\PlatformOperationGate::class)
            ->number('products_categories', 'maximumProductsPerStore', self::PRODUCT_LIMIT);

        return app(\App\Services\App\FamilyStorefrontService::class)->productLimit($store->loadMissing('productiveFamily'), $platform);
    }

        private function familyStore(
        Request $request,
    ): Store {
        $profile = AppProfile::query()
            ->where('user_id', $request->user()->id)
            ->first();

        abort_unless(
            $profile?->productive_family_id !== null,
            403,
            'هذا الحساب غير مرتبط بأسرة منتجة.',
        );

        $store = Store::query()
            ->where(
                'productive_family_id',
                $profile->productive_family_id,
            )
            ->first();

        abort_unless(
            $store !== null,
            404,
            'لم يتم العثور على متجر الأسرة.',
        );

        return $store;
    }

    private function ensureOwns(
        Request $request,
        Product $product,
    ): void {
        $store = $this->familyStore($request);

        abort_unless(
            (int) $product->store_id === (int) $store->id,
            403,
        );
    }

    private function payload(
        Product $product,
    ): array {
        $images = is_array($product->images)
            ? $product->images
            : [];

        $firstImage = $images[0] ?? null;

        return [
            'id' => $product->id,
            'store_id' => $product->store_id,
            'category_id' => $product->category_id,
            'name_ar' => $product->name_ar,
            'description_ar' => $product->description_ar,
            'price' => (float) $product->price,
            'compare_at_price' => $product->compare_at_price === null
                ? null
                : (float) $product->compare_at_price,
            'preparation_minutes' => (int) $product->preparation_minutes,
            'package_size' => $product->package_size ?? 'small',
            'calories' => $product->calories === null ? null : (int) $product->calories,
            'status' => $product->status,
            'is_available' => (bool) $product->is_available,
            'is_featured' => (bool) ($product->is_featured ?? false),
            'cashier_only' => (bool) ($product->cashier_only ?? false),
            'track_stock' => (bool) ($product->track_stock ?? false),
            'stock_quantity' => $product->track_stock ? (int) $product->stock_quantity : null,
            'images' => $images,
            'image_url' => is_string($firstImage)
                && $firstImage !== ''
                    ? (
                        filter_var($firstImage, FILTER_VALIDATE_URL) !== false
                            ? $firstImage
                            : Storage::disk('public')->url(
                                ltrim($firstImage, '/'),
                            )
                    )
                    : null,
            'video_url' => \App\Services\App\ProductVideoService::deliveryUrl($product->video_url ?? null),
            'video_published_at' => $product->video_published_at ?? null,
            'video_from_platform' => ($product->video_source ?? null) === \App\Services\App\ProductVideoService::PLATFORM,
            'created_at' => $product->created_at,
            'updated_at' => $product->updated_at,
        ];
    }
}