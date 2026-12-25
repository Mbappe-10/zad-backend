<?php

namespace App\Http\Controllers\Api\App;

use Illuminate\Support\Facades\Storage;
use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\Category;
use App\Models\City;
use App\Models\PlatformRecord;
use App\Services\App\MoyasarModeResolver;
use App\Models\PlatformControl;
use App\Models\Product;
use App\Models\Store;
use App\Services\App\FamilyStorefrontService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Throwable;

class BootstrapController extends Controller
{
    /** Most products the home feed sends, so every shop's dishes can show, not just the newest few. */
    private const HOME_PRODUCT_LIMIT = 200;

    /** The app rotates the home grid every 2 seconds; this is the same rotation's starting order. */
    private const HOME_ROTATION_SECONDS = 2;
    private const HOME_STORE_CANDIDATES = 200;
    private const HOME_FREE_STORE_LIMIT = 12;

    public function __invoke(): JsonResponse
    {
        $payload = Cache::remember(
            'app.bootstrap.v2',
            now()->addSeconds(60),
            function (): array {
$settings = AppSetting::query()
            ->where('is_public', true)
            ->orderBy('group')
            ->orderBy('key')
            ->get()
            ->mapWithKeys(function (AppSetting $setting): array {
                return [
                    $setting->key => $this->castSettingValue(
                        $setting->value,
                        $setting->type,
                    ),
                ];
            })->all();

        $gate = app(\App\Services\App\PlatformOperationGate::class);
        $categories = ! $gate->enabled('products_categories', 'categoriesEnabled', true) ? [] : Category::query()
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('sort_order')
            ->orderBy('name_ar')
            ->limit(20)
            ->get([
                'id',
                'parent_id',
                'name_ar',
                'name_en',
                'slug',
                'image_path',
                'sort_order',
            ])
            ->map(function (Category $category): array {
                return [
                    'id' => $category->id,
                    'parent_id' => $category->parent_id,
                    'name_ar' => $category->name_ar,
                    'name_en' => $category->name_en,
                    'slug' => $category->slug,
                    'image_url' => $this->publicUrl($category->image_path),
                    'sort_order' => $category->sort_order,
                ];
            })
            ->values()->all();

        $showOnlyOpenStores = $gate->enabled('stores', 'showOnlyOpenStores', true);
        $minStoreRating = $gate->number('stores', 'minimumRatingForVisibility', 0);
        $stores = $gate->enabled('stores', 'enabled', true) ? $this->featuredStores($gate, $showOnlyOpenStores, $minStoreRating) : [];

        /*
         * كل منتج في زاد سينك تابع لمتجر أسرة منتجة حقيقي.
         * نربط المنتجات بالمتاجر هنا حتى يرجع اسم المتجر مع المنتج،
         * ولا يضطر تطبيق Flutter إلى عرض اسم افتراضي غير موجود.
         */
        $products = (! $gate->enabled('products_categories', 'productsEnabled', true) || ! $gate->enabled('stores', 'enabled', true)) ? [] : Product::query()
            ->join('stores', 'stores.id', '=', 'products.store_id')
            ->whereNull('products.deleted_at')
            ->where('products.status', 'active')
            ->where('products.is_available', true)
            ->onlineVisible()
            ->whereNull('stores.deleted_at')
            ->where('stores.status', 'active')
            ->where('stores.is_open', true)
            ->whereNotNull('stores.name_ar')
            ->where('stores.name_ar', '<>', '')
            ->orderByDesc('products.updated_at')
            ->limit(self::HOME_PRODUCT_LIMIT)
            ->get([
                'products.id',
                'products.store_id',
                'products.category_id',
                'products.sku',
                'products.name_ar',
                'products.name_en',
                'products.description_ar',
                'products.description_en',
                'products.price',
                'products.compare_at_price',
                'products.preparation_minutes',
                'products.images',
                'products.variants',
                'products.ingredients',
                'products.package_size',
                'products.created_at',
                ...\App\Services\App\ProductVideoService::marketColumns(),
                'stores.productive_family_id as store_productive_family_id',
                'stores.name_ar as store_name_ar',
                'stores.name_en as store_name_en',
                'stores.slug as store_slug',
                'stores.description_ar as store_description_ar',
                'stores.description_en as store_description_en',
                'stores.logo_path as store_logo_path',
                'stores.cover_path as store_cover_path',
                'stores.rating as store_rating',
                'stores.rating_count as store_rating_count',
                'stores.working_hours as store_working_hours',
                'stores.is_open as store_is_open',
            ])
            ->map(function (Product $product): array {
                $images = $this->normalizeImages($product->images);

                $store = [
                    'id' => (int) $product->store_id,
                    'productive_family_id' =>
                        (int) $product->store_productive_family_id,
                    'name_ar' => $product->store_name_ar,
                    'name_en' => $product->store_name_en,
                    'slug' => $product->store_slug,
                    'description_ar' => $product->store_description_ar,
                    'description_en' => $product->store_description_en,
                    'logo_url' => $this->publicUrl(
                        $product->store_logo_path,
                    ),
                    'cover_url' => $this->publicUrl(
                        $product->store_cover_path,
                    ),
                    'rating' => (float) $product->store_rating,
                    'rating_count' => (int) $product->store_rating_count,
                    'working_hours' => $this->decodeJson(
                        $product->store_working_hours,
                    ),
                    'is_open' => (bool) $product->store_is_open,
                ];

                return [
                    'id' => $product->id,
                    'store_id' => $product->store_id,
                    'category_id' => $product->category_id,
                    'sku' => $product->sku,
                    'name_ar' => $product->name_ar,
                    'name_en' => $product->name_en,
                    'description_ar' => $product->description_ar,
                    'description_en' => $product->description_en,
                    'price' => (float) $product->price,
                    'compare_at_price' => $product->compare_at_price !== null
                        ? (float) $product->compare_at_price
                        : null,
                    'preparation_minutes' => (int) $product->preparation_minutes,
                    'package_size' => $product->package_size,
                    'images' => $images,
                    'primary_image_url' => $images[0] ?? null,
                    'variants' => $this->decodeJson($product->variants),
                    'ingredients' => $this->decodeJson($product->ingredients),
                    'is_available' => true,
                    'created_at' => $product->created_at?->toIso8601String(),
                    // Cleared below for clips over the store's plan limit, once the plan is resolved.
                    'video_url' => \App\Services\App\ProductVideoService::deliveryUrl($product->video_url ?? null),
                    'video_published_at' => $product->video_published_at?->toIso8601String(),
                    'video_sound' => (bool) ($product->video_sound ?? false),
                    '_video_source' => $product->video_source ?? null,

                    // الربط المباشر الذي تستخدمه بطاقة المنتج في Flutter.
                    'store_name_ar' => $product->store_name_ar,
                    'store_name_en' => $product->store_name_en,
                    'store' => $store,
                ];
            })
            ->values()->all();

        // The public checkout gate must enforce the actual payment mode,
        // not just the owner dashboard toggle.
        $paymentGatewayEnabled = app(MoyasarModeResolver::class)->availableForCheckout();

        $gate = app(\App\Services\App\PlatformOperationGate::class);
        $banners = $gate->isAdvertisementsEnabled() ? $this->homeBanners() : [];

        $cities = City::query()
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name_ar')
            ->get([
                'id',
                'code',
                'name_ar',
                'name_en',
                'delivery_base_fee',
            ])
            ->map(function (City $city): array {
                return [
                    'id' => $city->id,
                    'code' => $city->code,
                    'name_ar' => $city->name_ar,
                    'name_en' => $city->name_en,
                    'delivery_base_fee' => (float) $city->delivery_base_fee,
                ];
            })
            ->values()->all();
                return [
                    'app' => [
                        'name' => 'ZAD Sync',
                        'version' => '1.0.0',
                        'guest_first' => $gate->isGuestCheckoutEnabled(),
                    ],
                    'settings' => $settings,
                    'payment_gateway_enabled' => $paymentGatewayEnabled,
                    'platform_controls' => $gate->publicControlsSnapshot(),
                    'categories' => $categories,
                    'featured_stores' => $stores,
                    'featured_products' => $products,
                    'banners' => $banners,
                    'cities' => $cities,
                ];
            },
        );

        // The catalog payload is cached, but an expired or revoked grant must
        // never leave a premium cover visible for the cache's remaining TTL.
        $storeIds = collect($payload['featured_stores'] ?? [])->pluck('id')
            ->merge(collect($payload['featured_products'] ?? [])->pluck('store_id'))
            ->filter()->unique()->values();
        if ($storeIds->isNotEmpty()) {
            $records = Store::query()->with('productiveFamily')->whereIn('id', $storeIds)->get()->keyBy('id');
            $service = app(FamilyStorefrontService::class);
            foreach ($payload['featured_stores'] as &$entry) {
                $record = $records->get($entry['id']);
                if ($record) {
                    $public = $service->publicStore($record);
                    $entry['cover_url'] = $public['design']['banner_url'];
                    $entry['plan'] = $public['plan'];
                    $entry['design'] = $public['design'];
                }
            }
            unset($entry);
            foreach ($payload['featured_products'] as &$entry) {
                $record = $records->get($entry['store_id']);
                if ($record && isset($entry['store'])) {
                    $public = $service->publicStore($record);
                    $entry['store']['cover_url'] = $public['design']['banner_url'];
                    $entry['store']['plan'] = $public['plan'];
                    $entry['store']['design'] = $public['design'];
                }
            }
            unset($entry);
            // Every product is kept and given an equal chance at the top; the tier is only a label.
            $window = (int) floor(now()->getTimestamp() / self::HOME_ROTATION_SECONDS);
            foreach ($payload['featured_products'] as &$entry) {
                $entry['tier'] = in_array($entry['store']['plan'] ?? null, ['gold', 'silver'], true) ? $entry['store']['plan'] : 'free';
            }
            unset($entry);
            // «يتجهز الحين»: each store's clips up to its plan's limit, and the ones the platform added.
            $clips = \App\Services\App\ProductVideoService::marketIds($payload['featured_products']);
            foreach ($payload['featured_products'] as &$entry) {
                if (! isset($clips[(int) $entry['id']])) {
                    $entry['video_url'] = null;
                    $entry['video_published_at'] = null;
                }
                unset($entry['_video_source']);
                $entry['_rotation'] = crc32($entry['id'].':'.$window);
            }
            unset($entry);
            usort($payload['featured_products'], fn ($a, $b) => $a['_rotation'] <=> $b['_rotation']);
            foreach ($payload['featured_products'] as &$entry) {
                unset($entry['_rotation']);
            }
            unset($entry);
        }

        // «على كيفك»: the home card and the store button appear only while the service is on.
        try {
            $kef = app(\App\Services\App\CustomRequestService::class)->settings();
            $payload['custom_requests'] = [
                'enabled' => (bool) $kef['enabled'] && \Illuminate\Support\Facades\Schema::hasTable('custom_requests'),
                'min_lead_minutes' => (int) $kef['min_lead_minutes'],
                'min_budget' => (float) $kef['min_budget'],
                'voice_max_seconds' => (int) $kef['voice_max_seconds'],
            ];
        } catch (\Throwable $exception) {
            report($exception);
            $payload['custom_requests'] = ['enabled' => false];
        }

        return response()->json($payload);
    }

    /**
     * يحول سجلات الداشبورد العامة إلى بانرات آمنة للتطبيق.
     *
     * الداشبورد يحفظ الإعلانات والكوبونات والعروض داخل platform_records.
     * لا نرسل الميزانية أو التكلفة أو بيانات التدقيق إلى تطبيق العميل.
     */

    /**
     * Gold and silver stores are never cut by the rating order, so a paid store is always listed.
     * Free stores fill the rest, up to HOME_FREE_STORE_LIMIT.
     */
    private function featuredStores(\App\Services\App\PlatformOperationGate $gate, bool $showOnlyOpenStores, float $minStoreRating): array
    {
        $rows = DB::table('stores')
            ->whereNull('deleted_at')
            ->where('status', 'active')
            ->when($showOnlyOpenStores, fn ($q) => $q->where('is_open', true))
            ->when($minStoreRating > 0, fn ($q) => $q->where('rating', '>=', $minStoreRating))
            ->orderByDesc('rating')
            ->orderByDesc('rating_count')
            ->limit(self::HOME_STORE_CANDIDATES)
            ->get([
                'id',
                'productive_family_id',
                'name_ar',
                'name_en',
                'slug',
                'description_ar',
                'description_en',
                'logo_path',
                'cover_path',
                'rating',
                'rating_count',
                'working_hours',
            ]);

        $families = Store::query()->with('productiveFamily')->whereIn('id', $rows->pluck('id'))->get()->keyBy('id');
        $service = app(FamilyStorefrontService::class);
        $rank = fn (object $row): int => match ($service->catalogEntitlement($families->get($row->id)?->productiveFamily)['plan'] ?? 'free') {
            'gold' => 0,
            'silver' => 1,
            default => 2,
        };

        $ranks = $rows->mapWithKeys(fn (object $row): array => [$row->id => $rank($row)]);
        $ordered = $rows->sortBy(fn (object $row): array => [$ranks[$row->id], -(float) $row->rating, -(int) $row->rating_count])->values();
        $paid = $ordered->filter(fn (object $row): bool => $ranks[$row->id] < 2);
        $free = $ordered->filter(fn (object $row): bool => $ranks[$row->id] === 2)->take(self::HOME_FREE_STORE_LIMIT);

        return $paid->concat($free)->map(function (object $store): array {
            return [
                'id' => $store->id,
                'productive_family_id' => $store->productive_family_id,
                'name_ar' => $store->name_ar,
                'name_en' => $store->name_en,
                'slug' => $store->slug,
                'description_ar' => $store->description_ar,
                'description_en' => $store->description_en,
                'logo_url' => $this->publicUrl($store->logo_path),
                'cover_url' => $this->publicUrl($store->cover_path),
                'rating' => (float) $store->rating,
                'rating_count' => (int) $store->rating_count,
                'working_hours' => $this->decodeJson($store->working_hours),
                'is_open' => true,
            ];
        })->values()->all();
    }

    private function homeBanners(): array
    {
        return PlatformRecord::query()
            ->whereIn('resource', [
                'ads',
                'advertisements',
                'coupons',
                'offers',
            ])
            ->whereNull('deleted_at')
            ->latest('updated_at')
            ->limit(100)
            ->get()
            ->filter(
                fn (PlatformRecord $record): bool =>
                    $this->isVisiblePromotion($record),
            )
            ->sort(function (PlatformRecord $left, PlatformRecord $right): int {
                $leftPriority = $this->priorityRank(
                    data_get($left->payload, 'priority', 'normal'),
                );
                $rightPriority = $this->priorityRank(
                    data_get($right->payload, 'priority', 'normal'),
                );

                if ($leftPriority !== $rightPriority) {
                    return $leftPriority <=> $rightPriority;
                }

                $leftOrder = $this->integerFromPayload(
                    $left->payload,
                    ['displayOrder', 'display_order', 'order'],
                    999999,
                );
                $rightOrder = $this->integerFromPayload(
                    $right->payload,
                    ['displayOrder', 'display_order', 'order'],
                    999999,
                );

                if ($leftOrder !== $rightOrder) {
                    return $leftOrder <=> $rightOrder;
                }

                return $right->id <=> $left->id;
            })
            ->take(20)
            ->map(fn (PlatformRecord $record): array =>
                $this->promotionPayload($record))
            ->values()
            ->all();
    }

    private function isVisiblePromotion(PlatformRecord $record): bool
    {
        $payload = is_array($record->payload) ? $record->payload : [];
        $status = strtolower((string) (
            $payload['status'] ?? $record->status ?? ''
        ));

        if (! in_array($status, ['active', 'scheduled'], true)) {
            return false;
        }

        if (! $this->booleanValue($payload['visible'] ?? true, true)) {
            return false;
        }

        $requiresApproval = $this->booleanValue(
            $payload['requiresApproval']
                ?? $payload['requires_approval']
                ?? false,
            false,
        );
        $approved = $this->booleanValue(
            $payload['approved'] ?? (! $requiresApproval),
            ! $requiresApproval,
        );

        if ($requiresApproval && ! $approved) {
            return false;
        }

        $startsAt = $this->dateFromPayload($payload, [
            'startAt',
            'startsAt',
            'startDate',
            'start_at',
            'starts_at',
            'start_date',
        ]);
        $endsAt = $this->dateFromPayload($payload, [
            'endAt',
            'endsAt',
            'endDate',
            'end_at',
            'ends_at',
            'end_date',
        ]);

        if ($startsAt !== null && $startsAt->isFuture()) {
            return false;
        }

        if ($endsAt !== null && $endsAt->isPast()) {
            return false;
        }

        $audience = strtolower((string) (
            $payload['audience']
                ?? $payload['targetAudience']
                ?? $payload['target_audience']
                ?? 'all'
        ));

        return in_array(
            $audience,
            ['', 'all', 'customer', 'customers', 'guests'],
            true,
        );
    }

    private function promotionPayload(PlatformRecord $record): array
    {
        $payload = is_array($record->payload) ? $record->payload : [];
        $kind = match ($record->resource) {
            'coupons' => 'coupon',
            'offers' => 'offer',
            default => 'advertisement',
        };

        $productId = $this->integerFromPayload(
            $payload,
            ['productId', 'product_id', 'targetId', 'target_id'],
            0,
        );
        $product = $productId > 0
            ? Product::query()->find($productId)
            : null;
        $storeId = $this->integerFromPayload(
            $payload,
            ['storeId', 'store_id'],
            (int) ($product?->store_id ?? 0),
        );
        $store = $storeId > 0
            ? DB::table('stores')->where('id', $storeId)->first()
            : null;

        $titleAr = $this->stringFromPayload(
            $payload,
            ['titleAr', 'title_ar', 'nameAr', 'name_ar', 'title', 'name'],
            match ($kind) {
                'coupon' => 'كوبون مميز من زاد سينك',
                'offer' => 'عرض مميز من زاد سينك',
                default => $product?->name_ar ?? 'إعلان مميز من زاد سينك',
            },
        );
        $titleEn = $this->stringFromPayload(
            $payload,
            ['titleEn', 'title_en', 'nameEn', 'name_en'],
            $product?->description_ar,
        );
        $descriptionAr = $this->stringFromPayload(
            $payload,
            [
                'descriptionAr',
                'description_ar',
                'subtitleAr',
                'subtitle_ar',
                'description',
            ],
            $product?->description_en,
        );
        $descriptionEn = $this->stringFromPayload(
            $payload,
            ['descriptionEn', 'description_en', 'subtitleEn', 'subtitle_en'],
            null,
        );
        $mediaType = strtolower($this->stringFromPayload(
            $payload,
            ['mediaType', 'media_type'],
            'image',
        ) ?? 'image');
        $mediaPath = $this->stringFromPayload(
            $payload,
            [
                'mediaUrl',
                'media_url',
                'imageUrl',
                'image_url',
                'bannerUrl',
                'banner_url',
            ],
            null,
        );
        $productImages = $product !== null
            ? $this->normalizeImages($product->images)
            : [];
        $duration = $this->integerFromPayload(
            $payload,
            ['duration', 'durationSeconds', 'duration_seconds'],
            4,
        );
        $oldPrice = (float) ($this->firstPayloadValue($payload, [
            'oldPrice', 'old_price', 'compareAtPrice', 'compare_at_price',
        ]) ?? $product?->compare_at_price ?? $product?->price ?? 0);
        $newPrice = (float) ($this->firstPayloadValue($payload, [
            'newPrice', 'new_price', 'offerPrice', 'offer_price',
        ]) ?? $product?->price ?? 0);
        $discount = $this->integerFromPayload(
            $payload,
            ['discountPercent', 'discount_percent'],
            $oldPrice > 0 && $newPrice < $oldPrice
                ? (int) round((($oldPrice - $newPrice) / $oldPrice) * 100)
                : 0,
        );
        $endsAt = $this->dateFromPayload($payload, [
            'couponEndsAt',
            'coupon_ends_at',
            'endAt',
            'endsAt',
            'endDate',
            'end_at',
            'ends_at',
            'end_date',
        ]);

        return [
            'id' => $record->id,
            'external_key' => $record->external_key,
            'kind' => $kind,
            'title_ar' => $titleAr,
            'title_en' => $titleEn,
            'description_ar' => $descriptionAr,
            'description_en' => $descriptionEn,
            'media_type' => $mediaType,
            'media_url' => $this->publicUrl(
                $mediaPath ?? ($productImages[0] ?? null),
            ),
            'duration_seconds' => min(max($duration, 3), 20),
            'sponsored' => $this->booleanValue(
                $payload['sponsored'] ?? $payload['isSponsored'] ?? true,
                true,
            ),
            'store_id' => $storeId > 0 ? $storeId : null,
            'store_name_ar' => $this->stringFromPayload(
                $payload,
                ['storeNameAr', 'store_name_ar'],
                $store?->name_ar,
            ),
            'store_name_en' => $this->stringFromPayload(
                $payload,
                ['storeNameEn', 'store_name_en'],
                $store?->name_en,
            ),
            'family_name_ar' => $this->stringFromPayload(
                $payload,
                ['familyNameAr', 'family_name_ar'],
                $store?->name_ar,
            ),
            'family_logo_url' => $this->publicUrl(
                $this->stringFromPayload(
                    $payload,
                    ['familyLogoUrl', 'family_logo_url'],
                    $store?->logo_path,
                ),
            ),
            'product_id' => $productId > 0 ? $productId : null,
            'product_name_ar' => $this->stringFromPayload(
                $payload,
                ['productNameAr', 'product_name_ar'],
                $product?->name_ar,
            ),
            'product' => $product === null ? null : [
                'id' => $product->id,
                'store_id' => $product->store_id,
                'category_id' => $product->category_id,
                'sku' => $product->sku,
                'name_ar' => $product->name_ar,
                'name_en' => $product->name_en,
                'description_ar' => $product->description_ar,
                'description_en' => $product->description_en,
                'price' => (float) $product->price,
                'compare_at_price' => $product->compare_at_price !== null
                    ? (float) $product->compare_at_price
                    : null,
                'preparation_minutes' => (int) $product->preparation_minutes,
                'package_size' => $product->package_size,
                'images' => $productImages,
                'primary_image_url' => $productImages[0] ?? null,
                'is_available' => (bool) $product->is_available,
                'store_name_ar' => $store?->name_ar,
                'store_name_en' => $store?->name_en,
                'store' => $store === null ? null : [
                    'id' => $store->id,
                    'name_ar' => $store->name_ar,
                    'name_en' => $store->name_en,
                    'logo_url' => $this->publicUrl($store->logo_path),
                    'cover_url' => $this->publicUrl($store->cover_path),
                ],
            ],
            'short_description_ar' => $this->stringFromPayload(
                $payload,
                ['shortDescriptionAr', 'short_description_ar'],
                $descriptionAr,
            ),
            'old_price' => $oldPrice > 0 ? $oldPrice : null,
            'new_price' => $newPrice > 0 ? $newPrice : null,
            'discount_percent' => min(max($discount, 0), 100),
            'ends_at' => $endsAt?->toISOString(),
            'card_background_color' => $this->stringFromPayload(
                $payload,
                ['cardBackgroundColor', 'card_background_color'],
                '#F4E4CC',
            ),
            'card_text_color' => $this->stringFromPayload(
                $payload,
                ['cardTextColor', 'card_text_color'],
                '#172033',
            ),
            'accent_color' => $this->stringFromPayload(
                $payload,
                ['accentColor', 'accent_color'],
                '#F47B20',
            ),
            'button_text_ar' => $this->stringFromPayload(
                $payload,
                ['buttonTextAr', 'button_text_ar', 'buttonText', 'button_text'],
                match ($kind) {
                    'coupon' => 'استخدم الكود واطلب العرض',
                    'offer' => 'اطلب العرض',
                    default => 'عرض المنتج',
                },
            ),
            'coupon_code' => $this->bannerCouponCode($payload, $kind),
            'action_type' => $this->stringFromPayload(
                $payload,
                ['targetType', 'target_type', 'actionType', 'action_type'],
                $productId > 0 ? 'product' : ($storeId > 0 ? 'store' : 'none'),
            ),
            'action_value' => $payload['productId']
                ?? $payload['product_id']
                ?? $payload['targetId']
                ?? $payload['target_id']
                ?? $payload['actionValue']
                ?? $payload['action_value']
                ?? null,
            'priority' => strtolower((string) (
                $payload['priority'] ?? 'normal'
            )),
            'display_order' => $this->integerFromPayload(
                $payload,
                ['displayOrder', 'display_order', 'order'],
                999999,
            ),
        ];
    }

    private function priorityRank(mixed $priority): int
    {
        return match (strtolower((string) $priority)) {
            'gold' => 0,
            'silver' => 1,
            default => 2,
        };
    }

    private function booleanValue(mixed $value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value === null || $value === '') {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private function dateFromPayload(array $payload, array $keys): ?Carbon
    {
        $value = $this->firstPayloadValue($payload, $keys);

        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value);
        } catch (Throwable) {
            return null;
        }
    }

    private function integerFromPayload(
        array $payload,
        array $keys,
        int $default,
    ): int {
        $value = $this->firstPayloadValue($payload, $keys);

        return is_numeric($value) ? (int) $value : $default;
    }

    /**
     * The ad form stores its own identifier in `code` (AD-xxxxxxxx). That is
     * not a discount code, so it must never be shown to customers as «كود».
     */
    private function bannerCouponCode(array $payload, string $kind): ?string
    {
        $explicit = $this->stringFromPayload($payload, ['couponCode', 'coupon_code'], null);
        if ($explicit !== null) {
            return $explicit;
        }
        $code = $this->stringFromPayload($payload, ['code'], null);
        if ($code === null || $kind !== 'coupon' || str_starts_with(strtoupper($code), 'AD-')) {
            return null;
        }

        return $code;
    }

    private function stringFromPayload(
        array $payload,
        array $keys,
        ?string $default,
    ): ?string {
        $value = $this->firstPayloadValue($payload, $keys);

        if (! is_string($value) || trim($value) === '') {
            return $default;
        }

        return trim($value);
    }

    private function firstPayloadValue(array $payload, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $payload)) {
                return $payload[$key];
            }
        }

        return null;
    }

    private function castSettingValue(mixed $value, ?string $type): mixed
    {
        return match ($type) {
            'boolean', 'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'integer', 'int' => (int) $value,
            'float', 'decimal', 'number' => (float) $value,
            'array', 'json', 'object' => $this->decodeJson($value),
            default => $value,
        };
    }

    private function decodeJson(mixed $value): mixed
    {
        if (is_array($value) || is_object($value) || $value === null) {
            return $value;
        }

        if (! is_string($value) || trim($value) === '') {
            return $value;
        }

        $decoded = json_decode($value, true);

        return json_last_error() === JSON_ERROR_NONE
            ? $decoded
            : $value;
    }

    private function normalizeImages(mixed $value): array
    {
        $images = $this->decodeJson($value);

        if (! is_array($images)) {
            return [];
        }

        return collect($images)
            ->filter(
                fn (mixed $image): bool =>
                    is_string($image) && trim($image) !== '',
            )
            ->map(
                fn (string $image): string =>
                    $this->publicUrl($image) ?? $image,
            )
            ->values()
            ->all();
    }

    private function publicUrl(?string $path): ?string
    {
        if ($path === null || trim($path) === '') {
            return null;
        }

        $cleanPath = trim($path);

        if (
            str_starts_with($cleanPath, 'http://') ||
            str_starts_with($cleanPath, 'https://')
        ) {
            $parsedPath = parse_url($cleanPath, PHP_URL_PATH);

            if (
                is_string($parsedPath) &&
                str_starts_with($parsedPath, '/storage/')
            ) {
                return $parsedPath;
            }

            return $cleanPath;
        }

        $cleanPath = ltrim($cleanPath, '/');

        if (str_starts_with($cleanPath, 'storage/')) {
            $cleanPath = substr(
                $cleanPath,
                strlen('storage/'),
            );
        }

        return Storage::disk('public')->url($cleanPath);
    }
}

