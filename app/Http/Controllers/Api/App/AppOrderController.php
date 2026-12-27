<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\DeliveryPricingRule;
use App\Models\Order;
use App\Models\OrderFeedbackItem;
use App\Models\OrderItem;
use App\Models\OrderJourneyProof;
use App\Models\OrderRating;
use App\Models\OrderStatusHistory;
use App\Models\PhoneVerification;
use App\Models\Product;
use App\Models\Store;
use App\Services\App\FamilyScheduleSlots;
use App\Services\App\PlatformOperationGate;
use App\Services\App\GuestSessionAuthenticator;
use App\Services\App\VehicleRecommendationService;
use App\Services\VehiclePricingService;
use App\Services\OrderSettlementService;
use App\Services\OrderJourneyRetentionService;
use App\Services\LaunchAttributionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AppOrderController extends Controller
{
    public function __construct(
        private readonly VehicleRecommendationService $vehicles,
        private readonly VehiclePricingService $pricing,
        private readonly OrderSettlementService $settlements,
        private readonly OrderJourneyRetentionService $journeyRetention,
        private readonly LaunchAttributionService $launchAttribution,
        private readonly PlatformOperationGate $operations,
        private readonly GuestSessionAuthenticator $guestAuthenticator,
    ) {
    }

    // Signed guest checkout keeps order ownership secure without a phone OTP.

    public function store(Request $request): JsonResponse
    {
        $this->operations->assertNewOrderAllowed();
        if ($request->user() === null) {
            $this->operations->assertGuestOrderAllowed();
        }
        if (is_array($request->input('schedule')) && ! empty($request->input('schedule.delivery_at'))) {
            $this->operations->assertScheduledOrderAllowed();
        }

        // New clients prove ownership through the signed guest session and an
        // idempotent checkout request ID. Older APKs may continue to send the
        // legacy verification token during the rollout.
        $sponsoredCheckout = $request->filled('sponsored_coupon_code');
        $signedCheckout = $sponsoredCheckout || $request->filled('checkout_request_id');
        $data = $request->validate([
            'sponsored_coupon_code' => ['nullable', 'string', 'min:6', 'max:191'],
            'guest_session_id' => ['required', 'string', 'max:36', 'exists:app_guest_sessions,id'],
            'verification_token' => [$signedCheckout ? 'nullable' : 'required', 'string'],
            'contact_phone' => [$signedCheckout ? 'required' : 'nullable', 'string', 'regex:/^05[0-9]{8}$/D'],
            'device_id' => [$signedCheckout ? 'required' : 'nullable', 'string', 'max:191'],
            'checkout_request_id' => [$signedCheckout ? 'required' : 'nullable', 'uuid'],
            'store_id' => ['required', 'integer', 'exists:stores,id'],
            'city_id' => ['nullable', 'integer', 'exists:cities,id'],
            'distance_km' => ['required', 'numeric', 'min:0', 'max:500'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'address' => ['required', 'array'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'driver_notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:60'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:50'],
            'items.*.options' => ['nullable', 'array'],
            'launch_session_token' => ['nullable', 'string', 'max:128'],
        ]);

        $verification = null;
        if ($signedCheckout) {
            // Guest ID alone is NOT authentication. Demand the actual session
            // token and the bound device before creating an unverified order.
            $this->guestAuthenticator->authenticate(
                $data['guest_session_id'],
                $this->guestAuthenticator->tokenFromRequest($request),
                $data['device_id'],
            );
        } else {
            $verification = $this->verifiedPhone(
                $data['verification_token'],
                $data['guest_session_id'],
            );
        }

        $store = Store::query()
            ->whereKey($data['store_id'])
            ->whereNull('deleted_at')
            ->where('status', 'active')
            ->where('is_open', true)
            ->first();

        if ($store === null) {
            throw ValidationException::withMessages([
                'store_id' => ['المتجر غير متاح لاستقبال الطلبات حاليًا.'],
            ]);
        }

        // ZAD_PROD_PICKUP_DISTANCE_GUARD_V1: reject invalid or duplicated delivery coordinates before pricing.
        $zadPickupLat = $store->pickup_latitude !== null ? (float) $store->pickup_latitude : null;
        $zadPickupLng = $store->pickup_longitude !== null ? (float) $store->pickup_longitude : null;
        $zadDeliveryLat = (float) $data['latitude'];
        $zadDeliveryLng = (float) $data['longitude'];
        $zadValidCoordinates = static fn (?float $lat, ?float $lng): bool =>
            $lat !== null && $lng !== null && is_finite($lat) && is_finite($lng)
            && abs($lat) <= 90 && abs($lng) <= 180
            && ($lat != 0.0 || $lng != 0.0);

        if (!$zadValidCoordinates($zadPickupLat, $zadPickupLng)) {
            throw ValidationException::withMessages([
                'delivery_location' => ['موقع استلام الأسرة غير صحيح. يرجى من الأسرة تحديث موقعها الرسمي من حسابي قبل استقبال الطلبات.'],
            ]);
        }
        if (!$zadValidCoordinates($zadDeliveryLat, $zadDeliveryLng)) {
            throw ValidationException::withMessages([
                'delivery_location' => ['موقع توصيل العميل غير صحيح. يرجى إعادة تحديد موقع التوصيل.'],
            ]);
        }
        if (round($zadPickupLat, 7) === round($zadDeliveryLat, 7)
            && round($zadPickupLng, 7) === round($zadDeliveryLng, 7)) {
            throw ValidationException::withMessages([
                'delivery_location' => ['موقع استلام الأسرة مطابق لموقع العميل. تأكد من الموقع الرسمي للأسرة وموقع التوصيل ثم حاول مجددًا.'],
            ]);
        }

        // ZAD_PAYMENT_DISTANCE_INSTALLED: delivery distance is authoritative on Laravel.
        $distanceKm = $this->distanceKm(
            $store->pickup_latitude !== null ? (float) $store->pickup_latitude : null,
            $store->pickup_longitude !== null ? (float) $store->pickup_longitude : null,
            (float) $data['latitude'],
            (float) $data['longitude'],
            (float) $data['distance_km'],
        );
        // ZAD_PROD_PICKUP_DISTANCE_GUARD_V1: never save/price a delivery with zero or invalid road distance.
        if (!is_finite($distanceKm) || $distanceKm <= 0.0) {
            throw ValidationException::withMessages([
                'delivery_location' => ['تعذر تحديد مسافة توصيل صحيحة. يرجى التحقق من الموقعين وإعادة المحاولة.'],
            ]);
        }

        $requestedProductIds = collect($data['items'])
            ->pluck('product_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        $products = Product::query()
            ->whereIn('id', $requestedProductIds)
            ->where('store_id', $store->id)
            ->whereNull('deleted_at')
            ->where('status', 'active')
            ->where('is_available', true)
            ->onlineVisible()
            ->get()
            ->keyBy('id');

        if ($products->count() !== $requestedProductIds->count()) {
            throw ValidationException::withMessages([
                'items' => ['بعض المنتجات غير متاحة أو ليست من المتجر المحدد.'],
            ]);
        }

        // Cashier Zad stock: a tracked product cannot be ordered beyond what is left.
        // Lines for the same product are added up, so splitting an order cannot get past the stock.
        $wanted = [];
        foreach ($data['items'] as $item) {
            $wanted[(int) $item['product_id']] = ($wanted[(int) $item['product_id']] ?? 0) + (int) $item['quantity'];
        }
        $stockLive = app(\App\Services\App\CashierInventoryService::class)->active(\App\Models\Store::query()->find($products->first()?->store_id));
        foreach ($wanted as $productId => $quantity) {
            $stocked = $products[$productId] ?? null;
            if ($stockLive && $stocked && $stocked->track_stock && $quantity > (int) $stocked->stock_quantity) {
                throw ValidationException::withMessages([
                    'items' => [(int) $stocked->stock_quantity > 0
                        ? 'باقي '.(int) $stocked->stock_quantity.' فقط من '.$stocked->name_ar.'.'
                        : 'نفذت كمية '.$stocked->name_ar.'.'],
                ]);
            }
        }

        $sizes = [
            'small' => 1,
            'medium' => 2,
            'large' => 3,
            'family' => 4,
        ];

        $packageSize = 'small';
        $subtotal = 0.0;
        $fulfillmentMode = Order::FULFILLMENT_READY_NOW;

        foreach ($data['items'] as $item) {
            $product = $products[(int) $item['product_id']];
            $quantity = (int) $item['quantity'];
            $preparationMode = $this->productPreparationMode($product);

            $subtotal += (float) $product->price * $quantity;

            if ($preparationMode === Product::PREPARATION_MADE_TO_ORDER) {
                $fulfillmentMode = Order::FULFILLMENT_LIVE_PREPARATION;
            }

            $productPackageSize = $product->package_size ?? 'small';

            if (
                ($sizes[$productPackageSize] ?? 1) >
                ($sizes[$packageSize] ?? 1)
            ) {
                $packageSize = $productPackageSize;
            }
        }

        $this->operations->assertMinimumOrderAmount($subtotal);

        $vehicleRecommendation = $this->vehicles->recommend(
            $packageSize,
            $distanceKm,
        );

        $cityId = $data['city_id'] ?? $store->city_id;
        // ZAD_VEHICLE_PRICING_SERVICE
        $deliveryFee = $this->pricing->quote(
            $cityId !== null ? (int) $cityId : null,
            $vehicleRecommendation,
            $distanceKm,
        );

        $order = DB::transaction(function () use (
            $request,
            $data,
            $verification,
            $signedCheckout,
            $sponsoredCheckout,
            $store,
            $products,
            $subtotal,
            $packageSize,
            $vehicleRecommendation,
            $fulfillmentMode,
            $deliveryFee,
            $distanceKm,
        ): Order {
            if ($signedCheckout) {
                // Serialize retries for one guest; concurrent timeouts must
                // never create a second order or initiate a second payment.
                \App\Models\AppGuestSession::query()->whereKey($data['guest_session_id'])
                    ->lockForUpdate()->firstOrFail();
                $prior = Order::query()
                    ->where('guest_session_id', $data['guest_session_id'])
                    ->where('checkout_request_id', $data['checkout_request_id'])
                    ->first();
                if ($prior !== null) {
                    $hasFunding = DB::table('sponsored_order_fundings')
                        ->where('order_id', $prior->id)
                        ->where('funding_source', 'zad_platform')
                        ->where('status', 'committed')
                        ->exists();
                    if ($sponsoredCheckout !== $hasFunding) {
                        throw ValidationException::withMessages([
                            'checkout_request_id' => ['Checkout retry does not match original funding.'],
                        ]);
                    }
                    return $prior;
                }
            }
            $order = Order::query()->create([
                'number' => $this->generateOrderNumber(),
                'customer_id' => null,
                'guest_session_id' => $data['guest_session_id'],
                'checkout_request_id' => $signedCheckout ? $data['checkout_request_id'] : null,
                'contact_phone' => $signedCheckout ? $data['contact_phone'] : $verification->phone,
                // Existing cached web clients interpret "verified" as an
                // immediate release, so they also skip the removed OTP screen.
                'contact_verification_state' => $signedCheckout ? 'verified' : null,
                'store_id' => $store->id,
                'city_id' => $data['city_id'] ?? $store->city_id,
                'status' => Order::STATUS_PENDING,
                'payment_status' => Order::PAYMENT_UNPAID,
                'fulfillment_mode' => $fulfillmentMode,
                'subtotal' => round($subtotal, 2),
                'delivery_fee' => $deliveryFee,
                'discount' => 0,
                'tax' => 0,
                'total' => round($subtotal + $deliveryFee, 2),
                'delivery_address' => $data['address'],
                'delivery_distance_km' => $distanceKm,
                'delivery_latitude' => (float) $data['latitude'],
                'delivery_longitude' => (float) $data['longitude'],
                'pickup_address' => $store->pickup_address,
                'pickup_latitude' => $store->pickup_latitude,
                'pickup_longitude' => $store->pickup_longitude,
                'notes' => $data['notes'] ?? null,
                'driver_notes' => $data['driver_notes'] ?? null,
                'package_size' => $packageSize,
                'recommended_vehicle_type' => $vehicleRecommendation,
            ]);

            foreach ($data['items'] as $item) {
                $product = $products[(int) $item['product_id']];
                $quantity = (int) $item['quantity'];
                $unitPrice = (float) $product->price;

                OrderItem::query()->create([
                    'order_id' => $order->id,
                    'product_id' => $product->id,
                    'product_name' => $product->name_ar,
                    'preparation_mode' => $this->productPreparationMode($product),
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'total' => round($unitPrice * $quantity, 2),
                    'options' => $item['options'] ?? null,
                ]);
            }

            // ZAD_SPONSORED_ORDER_STORE_V1: atomic funding, no Moyasar receipt.
            if ($sponsoredCheckout) {
                app(\App\Services\SponsoredCouponRedemptionService::class)->redeem(
                    $data['sponsored_coupon_code'],
                    $order,
                    $data['items'],
                    (int) round((float) $order->subtotal * 100),
                    (int) round((float) $order->delivery_fee * 100),
                    (int) round((float) $order->tax * 100),
                    $data['checkout_request_id']
                );
            }
            // ZAD_SAVE_ORDER_SCHEDULE
            $schedInput = $request->input('schedule');
            if (is_array($schedInput) && ! empty($schedInput['delivery_at'])) {
                // Families cook to order: a scheduled time must leave them at
                // least the minimum lead time (2 minutes grace for checkout).
                $leadMinutes = $this->scheduleMinLeadMinutes();
                $earliest = now()->addMinutes(max(0, $leadMinutes - 2));
                $schedData = \Illuminate\Support\Facades\Validator::make($schedInput, [
                    'delivery_at' => ['required', 'date', 'after:'.$earliest->toIso8601String()],
                    'occasion' => ['nullable', 'string', 'max:120'],
                    'guest_count' => ['nullable', 'integer', 'min:1', 'max:10000'],
                ])->validate();
                $this->assertFreeSlot($store, \Illuminate\Support\Carbon::parse($schedData['delivery_at'])->utc(), $data['guest_session_id']);

                \App\Models\OrderSchedule::query()->create([
                    'order_id' => $order->id,
                    'delivery_at' => \Illuminate\Support\Carbon::parse($schedData['delivery_at'])->utc(),
                    'occasion' => trim((string) ($schedData['occasion'] ?? '')) ?: 'طلب مجدول',
                    'guest_count' => $schedData['guest_count'] ?? null,
                    'family_status' => 'pending',
                ]);
            }

            return $order;
        });

        if (! $sponsoredCheckout) {
            try {
                app(\App\Services\Market\MarketOfferService::class)->applyTo($order);
            } catch (Throwable $exception) {
                // An offer must never block a valid customer order.
                report($exception);
            }
        }

        try {
            $this->launchAttribution->attributeOrder(
                $order,
                $data['launch_session_token']
                    ?? $request->header('X-ZAD-Launch-Session'),
                $data['guest_session_id'],
            );
        } catch (Throwable $exception) {
            // Attribution must never block a valid customer order.
            report($exception);
        }

        $sponsoredFunded = DB::table('sponsored_order_fundings')
            ->where('order_id', $order->id)
            ->where('funding_source', 'zad_platform')
            ->where('status', 'committed')
            ->exists();

        if ($sponsoredCheckout && !$sponsoredFunded) {
            throw ValidationException::withMessages([
                'sponsored_coupon_code' => ['Sponsored funding is not committed.'],
            ]);
        }

        return response()->json([
            'message' => 'تم إنشاء الطلب بنجاح.',
            'data' => $order->load(['items', 'store', 'schedule']),
            'vehicle_recommendation' => $vehicleRecommendation,
            'sponsored_funded' => $sponsoredFunded,
            'amount_due' => $sponsoredFunded ? 0 : (float) $order->total,
        ], 201);
    }

    /** Public checkout rules the app shows before payment. */
    public function rules(Request $request): JsonResponse
    {
        $data = $request->validate(['store_id' => ['nullable', 'integer', 'min:1']]);
        $slots = app(FamilyScheduleSlots::class);
        $store = isset($data['store_id']) ? Store::query()->find($data['store_id']) : null;
        $gap = $store === null ? 0 : $slots->gapMinutes($store);

        return response()->json(['data' => [
            'schedule_min_lead_minutes' => $this->scheduleMinLeadMinutes(),
            'schedule_gap_minutes' => $gap,
            // Times only: nothing about who ordered or what.
            'busy_times' => $gap === 0 ? [] : $slots->busyTimes($store, $gap, $request->header('X-Guest-Session'))
                ->map(fn (\Illuminate\Support\Carbon $time): string => $time->toIso8601String())->all(),
        ]]);
    }

    /** Two customers never get the same time from one family; the store row is locked so they cannot race. */
    private function assertFreeSlot(Store $store, \Illuminate\Support\Carbon $wanted, string $guestSessionId): void
    {
        $slots = app(FamilyScheduleSlots::class);
        $gap = $slots->gapMinutes($store);
        if ($gap === 0) {
            return;
        }
        Store::query()->whereKey($store->id)->lockForUpdate()->first();
        $free = $slots->firstFree($wanted, $slots->busyTimes($store, $gap, $guestSessionId), $gap);
        if (! $free->equalTo($wanted)) {
            throw ValidationException::withMessages([
                'schedule' => ['الأسرة عندها طلب ثاني قريب من هذا الوقت. أقرب موعد متاح: '.FamilyScheduleSlots::label($free).'.'],
            ]);
        }
    }

    private function scheduleMinLeadMinutes(): int
    {
        return (int) min(10080, max(0, $this->operations->number('orders_sales', 'scheduleMinLeadMinutes', 15)));
    }

    public function index(Request $request): JsonResponse
    {
        $guestSessionId = trim((string) $request->header('X-Guest-Session', ''));

        if ($guestSessionId === '') {
            return response()->json(['data' => []]);
        }

        app(\App\Services\App\OrderGuestAccess::class)
            ->assertNewSession($request, $guestSessionId);

        $orders = Order::query()
            ->where('guest_session_id', $guestSessionId)
            ->latest()
            ->with(['items', 'store', 'driver', 'settlement'])
            ->get();

        // ZAD_SPONSORED_ORDER_LIST_V1: funding is verified server-side.
        $fundedOrderIds = \Illuminate\Support\Facades\DB::table('sponsored_order_fundings')
            ->whereIn('order_id', $orders->pluck('id'))
            ->where('funding_source', 'zad_platform')
            ->where('status', 'committed')
            ->pluck('order_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $fundedLookup = array_fill_keys($fundedOrderIds, true);
        $payload = $orders->map(function (Order $order) use ($fundedLookup): array {
            $order->loadMissing('schedule');
            $data = $order->toArray();
            $data['sponsored_funded'] = isset($fundedLookup[$order->id]);
            return $data;
        });

        return response()->json(['data' => $payload]);
    }

    public function show(Request $request, Order $order): JsonResponse
    {
        $guestSessionId = trim((string) $request->header('X-Guest-Session', ''));

        $allowedByGuest = false;
        if ($guestSessionId !== '' &&
            $order->guest_session_id === $guestSessionId) {
            $allowedByGuest = app(\App\Services\App\OrderGuestAccess::class)
                ->allows($request, $order);
        }

        $allowedByCustomer =
            $request->user() !== null &&
            $order->customer_id !== null &&
            $order->customer_id ===
                $request->user()->appProfile?->customer_id;

        abort_unless($allowedByGuest || $allowedByCustomer, 403);
        abort_unless(
            $order->isPaidOrSponsoredFunded(),
            402,
            'يجب إتمام الدفع قبل فتح تتبع الطلب.',
        );

        $order->load([
            'items',
            'store',
            'driver',
            'history',
            'settlement',
            'deliveryVerification',
            'rating',
            'journeyProofs',
            'schedule',
        ]);

        $payload = $order->toArray();
        $payload['delivery_receipt_available'] = in_array(
            $order->status,
            [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED],
            true,
        );
        $payload['delivery_feedback_submitted'] = $order->rating !== null;

        // ZAD_CUSTOMER_TRACKING_PROOFS_V1
        $familyReadyProof = $order->journeyProofs
            ->first(fn (OrderJourneyProof $proof): bool =>
                $proof->stage === 'family_ready' && filled($proof->photo_path));

        $deliveryDocumented = in_array($order->status, [
            Order::STATUS_DELIVERED,
            Order::STATUS_COMPLETED,
        ], true);

        $deliveryProof = $deliveryDocumented
            ? ($order->journeyProofs
                ->first(fn (OrderJourneyProof $proof): bool =>
                    $proof->stage === 'driver_delivery' && filled($proof->photo_path))
                ?? $order->journeyProofs
                    ->first(fn (OrderJourneyProof $proof): bool =>
                        $proof->stage === 'customer_arrival' && filled($proof->photo_path)))
            : null;

        $payload['tracking_proofs'] = collect([
            $familyReadyProof !== null
                ? $this->customerTrackingProof(
                    $familyReadyProof,
                    'family_ready',
                    'اعتماد جاهزية الطلب',
                    'هذا هو طلبك بعد التجهيز والتغليف من الأسرة المنتجة.',
                )
                : null,
            $deliveryProof !== null
                ? $this->customerTrackingProof(
                    $deliveryProof,
                    'customer_delivery',
                    'تم تسليم الطلب لك',
                    'اكتمل التسليم بعد توثيقه بالصورة من المندوب.',
                )
                : null,
        ])->filter()->values()->all();

        return response()->json(['data' => $payload]);
    }

    /**
     * @return array<string, mixed>
     */
    private function customerTrackingProof(
        OrderJourneyProof $proof,
        string $stage,
        string $title,
        string $description,
    ): array {
        return [
            'id' => $proof->id,
            'stage' => $stage,
            'title' => $title,
            'description' => $description,
            // Direct Cloudinary URL shared by mobile and Flutter Web.
            'photo_url' => $proof->photo_url,
            'documented_at' => $proof->created_at,
        ];
    }

    /**
     * Serve customer tracking media through Laravel instead of relying on
     * the Windows public/storage link.
     */
    public function trackingProofMedia(
        OrderJourneyProof $proof,
    ): StreamedResponse {
        abort_if(
            blank($proof->photo_path) ||
                ! Storage::disk('public')->exists($proof->photo_path),
            404,
        );

        return Storage::disk('public')->response(
            $proof->photo_path,
            null,
            [
                'Cache-Control' => 'private, max-age=300',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    public function deliveryReceipt(Request $request, Order $order): JsonResponse
    {
        $this->ensureCustomerOwnsOrder($request, $order);
        abort_unless($order->isPaidOrSponsoredFunded(), 402, 'يجب إتمام الدفع أولًا.');
        abort_unless(
            in_array($order->status, [
                Order::STATUS_DELIVERED,
                Order::STATUS_COMPLETED,
            ], true),
            422,
            'تتاح صفحة التقييم بعد توثيق تسليم الطلب.',
        );

        $payload = [
            'order_id' => $order->id,
            'status' => 'verified',
            'delivery_documented' => true,
            'rating_submitted' => $order->rating()->exists(),
        ];

        return response()->json(['data' => $payload]);
    }

    public function rateDelivery(Request $request, Order $order): JsonResponse
    {
        abort_unless($this->operations->enabled('stores', 'ratingsEnabled', true), 403, 'التقييمات متوقفة مؤقتًا من مركز التحكم.');
        $this->ensureCustomerOwnsOrder($request, $order);
        abort_unless(
            in_array($order->status, Order::completedStatuses(), true),
            422,
            'لا يمكن إرسال التقييم قبل إثبات استلام الطلب.',
        );
        $data = $request->validate([
            'arrival_condition' => ['required', 'in:perfect,good,issue'],
            'driver_score' => ['required', 'integer', 'between:1,5'],
            'driver_tags' => ['nullable', 'array', 'max:4'],
            'driver_tags.*' => ['string', 'in:on_time,protected_order,polite,smooth_delivery'],
            'food_quality_score' => ['required', 'integer', 'between:1,5'],
            'cleanliness_packaging_score' => ['required', 'integer', 'between:1,5'],
            'order_accuracy_score' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:500'],
            'feedback_items' => ['nullable', 'array', 'max:6'],
            'feedback_items.*.subject_type' => ['required', 'string', 'in:driver,family,order'],
            'feedback_items.*.category' => [
                'required',
                'string',
                'in:arrival_condition,driver_service,food_quality,cleanliness_packaging,order_accuracy,other',
            ],
            'feedback_items.*.details' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $rating = DB::transaction(function () use ($request, $order, $data): OrderRating {
            $rating = OrderRating::query()->updateOrCreate(
                ['order_id' => $order->id],
                [
                    'customer_id' => $request->user()?->appProfile?->customer_id,
                    'guest_session_id' => $order->guest_session_id,
                    'driver_id' => $order->driver_id,
                    'store_id' => $order->store_id,
                    'arrival_condition' => $data['arrival_condition'],
                    'driver_score' => $data['driver_score'],
                    'driver_tags' => $data['driver_tags'] ?? [],
                    'food_quality_score' => $data['food_quality_score'],
                    'cleanliness_packaging_score' => $data['cleanliness_packaging_score'],
                    'order_accuracy_score' => $data['order_accuracy_score'],
                    'comment' => $data['comment'] ?? null,
                    'submitted_at' => now(),
                ],
            );

            if ($order->driver_id !== null) {
                $driverAverage = OrderRating::query()
                    ->where('driver_id', $order->driver_id)
                    ->avg('driver_score');
                DB::table('drivers')->where('id', $order->driver_id)->update([
                    'rating' => round((float) $driverAverage, 2),
                    'updated_at' => now(),
                ]);
            }

            $storeAverage = OrderRating::query()
                ->where('store_id', $order->store_id)
                ->get()
                ->avg(fn (OrderRating $item): float => (
                    $item->food_quality_score
                    + $item->cleanliness_packaging_score
                    + $item->order_accuracy_score
                ) / 3);
            DB::table('stores')->where('id', $order->store_id)->update([
                'rating' => round((float) $storeAverage, 2),
                'updated_at' => now(),
            ]);

            OrderStatusHistory::query()->create([
                'order_id' => $order->id,
                'from_status' => $order->status,
                'to_status' => $order->status,
                'note' => 'أرسل العميل تقييم المندوب والأسرة المنتجة.',
                'changed_by' => $request->user()?->id,
            ]);

            OrderFeedbackItem::query()
                ->where('order_id', $order->id)
                ->where('order_rating_id', $rating->id)
                ->delete();

            foreach ($data['feedback_items'] ?? [] as $item) {
                $subjectId = match ($item['subject_type']) {
                    'driver' => $order->driver_id,
                    'family' => $order->store?->productive_family_id,
                    default => $order->id,
                };

                OrderFeedbackItem::query()->create([
                    'order_id' => $order->id,
                    'order_rating_id' => $rating->id,
                    'subject_type' => $item['subject_type'],
                    'subject_id' => $subjectId,
                    'category' => $item['category'],
                    'details' => trim($item['details']),
                    'status' => 'new',
                    'visible_to_subject' => true,
                ]);
            }

            return $rating;
        });

        if (
            $data['arrival_condition'] === 'issue'
            || count($data['feedback_items'] ?? []) > 0
        ) {
            try {
                $this->journeyRetention->holdForProblem(
                    $order,
                    'تجميد تلقائي بسبب بلاغ العميل في تقييم الطلب.',
                );
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        return response()->json([
            'message' => 'شكرًا لك، تم حفظ تقييمك.',
            'data' => $rating,
        ]);
    }
    public function confirmDelivery(Request $request, Order $order): JsonResponse
    {
        $guestSessionId = trim((string) $request->header('X-Guest-Session', ''));

        $allowedByGuest = false;
        if ($guestSessionId !== '' &&
            $order->guest_session_id === $guestSessionId) {
            $allowedByGuest = app(\App\Services\App\OrderGuestAccess::class)
                ->allows($request, $order);
        }

        $allowedByCustomer =
            $request->user() !== null &&
            $order->customer_id !== null &&
            $order->customer_id === $request->user()->appProfile?->customer_id;

        abort_unless($allowedByGuest || $allowedByCustomer, 403);
        abort_unless(
            in_array($order->status, Order::completedStatuses(), true),
            422,
            'لا يمكن تأكيد الاستلام قبل أن يسلم المندوب الطلب.',
        );

        $settlement = $order->settlement
            ?? $this->settlements->prepare($order, $request->user()?->id);

        abort_if(
            $settlement->status === 'held',
            422,
            'التسوية موقوفة بقرار من الإدارة ولا يمكن تحريرها قبل المراجعة.',
        );

        return response()->json([
            'message' => 'تم تأكيد استلام الطلب، وسيتم تحرير المستحقات آليًا حسب دورة التسوية.',
            'data' => [
                'order' => $order->fresh(),
                'settlement' => $settlement,
            ],
        ]);
    }

    private function ensureCustomerOwnsOrder(Request $request, Order $order): void
    {
        $guestSessionId = trim((string) $request->header('X-Guest-Session', ''));
        $allowedByGuest = false;
        if ($guestSessionId !== '' &&
            $order->guest_session_id === $guestSessionId) {
            $allowedByGuest = app(\App\Services\App\OrderGuestAccess::class)
                ->allows($request, $order);
        }
        $allowedByCustomer =
            $request->user() !== null &&
            $order->customer_id !== null &&
            $order->customer_id === $request->user()->appProfile?->customer_id;

        abort_unless($allowedByGuest || $allowedByCustomer, 403);
    }
    private function distanceKm(
        ?float $pickupLatitude,
        ?float $pickupLongitude,
        float $deliveryLatitude,
        float $deliveryLongitude,
        float $fallback,
    ): float {
        // ZAD_ROAD_DISTANCE_PRODUCTION_V1: retain legacy method only as explicit kill-switch.
        if ((bool) config('zad_routing.enabled', false)) {
            if ($pickupLatitude === null || $pickupLongitude === null) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'delivery_location' => 'يجب على الأسرة المنتجة تحديد موقع الاستلام أولًا.',
                ]);
            }
            return app(\App\Services\HeiGitRoutingService::class)->distanceKm(
                $pickupLatitude,
                $pickupLongitude,
                $deliveryLatitude,
                $deliveryLongitude
            );
        }

        if ($pickupLatitude === null || $pickupLongitude === null) {
            return round(max($fallback, 0), 2);
        }

        $earthRadiusKm = 6371.0088;
        $latitudeDelta = deg2rad($deliveryLatitude - $pickupLatitude);
        $longitudeDelta = deg2rad($deliveryLongitude - $pickupLongitude);
        $a = sin($latitudeDelta / 2) ** 2
            + cos(deg2rad($pickupLatitude))
            * cos(deg2rad($deliveryLatitude))
            * sin($longitudeDelta / 2) ** 2;

        return round($earthRadiusKm * 2 * atan2(sqrt($a), sqrt(1 - $a)), 2);
    }
    private function deliveryFee(?int $cityId, float $distanceKm): float
    {
        $rule = DeliveryPricingRule::query()
            ->where('is_active', true)
            ->whereNull('vehicle_id')
            ->where(fn ($query) => $query
                ->whereNull('city_id')
                ->orWhere('city_id', $cityId))
            ->orderBy('priority')
            ->first();

        $cityBaseFee = $cityId !== null
            ? (float) (City::query()->whereKey($cityId)->value('delivery_base_fee') ?? 0)
            : 0;

        $base = (float) ($rule?->base_fee ?? $cityBaseFee);
        $perKm = (float) ($rule?->per_km_fee ?? 0);
        $minimum = (float) ($rule?->minimum_fee ?? 0);
        $multiplier = max((float) ($rule?->surge_multiplier ?? 1), 0);

        return round(
            max($minimum, ($base + ($perKm * max($distanceKm, 0))) * $multiplier),
            2,
        );
    }

    private function productPreparationMode(Product $product): string
    {
        return in_array(
            $product->preparation_mode,
            Product::preparationModes(),
            true,
        )
            ? $product->preparation_mode
            : Product::PREPARATION_MADE_TO_ORDER;
    }

    private function verifiedPhone(
        string $verificationToken,
        string $guestSessionId,
    ): PhoneVerification {
        try {
            $token = decrypt($verificationToken);
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'verification_token' => ['توثيق رقم الجوال غير صالح.'],
            ]);
        }

        $verification = PhoneVerification::query()
            ->whereKey($token['id'] ?? 0)
            ->whereNotNull('verified_at')
            ->first();

        if (
            $verification === null ||
            ($token['expires'] ?? 0) < now()->timestamp
        ) {
            throw ValidationException::withMessages([
                'verification_token' => ['انتهت صلاحية توثيق رقم الجوال.'],
            ]);
        }

        if (
            isset($token['phone']) &&
            (string) $token['phone'] !== (string) $verification->phone
        ) {
            throw ValidationException::withMessages([
                'verification_token' => ['بيانات توثيق رقم الجوال غير متطابقة.'],
            ]);
        }

        if (($token['purpose'] ?? null) !== 'checkout') {
            throw ValidationException::withMessages([
                'verification_token' => [
                    'رمز التحقق غير مخصص لإنشاء طلب.',
                ],
            ]);
        }

        if (
            isset($token['guest_session_id'])
            && (string) $token['guest_session_id'] !== $guestSessionId
        ) {
            throw ValidationException::withMessages([
                'verification_token' => [
                    'رمز التحقق لا يخص جلسة هذا الجهاز.',
                ],
            ]);
        }

        if (
            $verification->guest_session_id !== null &&
            $verification->guest_session_id !== $guestSessionId
        ) {
            throw ValidationException::withMessages([
                'verification_token' => ['توثيق رقم الجوال لا يخص جلسة هذا الجهاز.'],
            ]);
        }

        return $verification;
    }

    private function generateOrderNumber(): string
    {
        do {
            $number =
                'ZADSYNC-'.
                now()->format('ymd').
                '-'.
                Str::upper(Str::random(6));
        } while (
            Order::withTrashed()
                ->where('number', $number)
                ->exists()
        );

        return $number;
    }

    public function recoverByPhone(Request $request): JsonResponse
    {
        $guestSessionId = trim((string) $request->header('X-Guest-Session', ''));
        abort_unless($guestSessionId !== '', 401, 'جلسة الضيف مطلوبة.');

        $data = $request->validate([
            'phone' => ['required', 'string', 'regex:/^05[0-9]{8}$/D'],
            'device_id' => ['required', 'string', 'max:191'],
            'order_number' => ['nullable', 'string', 'max:64'],
        ]);

        $session = $this->guestAuthenticator->authenticate(
            $guestSessionId,
            $this->guestAuthenticator->tokenFromRequest($request),
            $data['device_id'],
        );

        $query = Order::query()
            ->where('contact_phone', $data['phone'])
            ->where('payment_status', Order::PAYMENT_PAID);

        $orderNumber = trim((string) ($data['order_number'] ?? ''));
        if ($orderNumber !== '') {
            $query->where(function ($q) use ($orderNumber): void {
                $q->where('number', $orderNumber);
                if (ctype_digit($orderNumber)) {
                    $q->orWhere('id', (int) $orderNumber);
                }
            });
        }

        $orders = $query->orderByDesc('id')->limit(20)->get();
        if ($orders->isEmpty()) {
            return response()->json([
                'message' => 'لا توجد طلبات مدفوعة مسجلة على رقم الجوال المدخل.',
                'recovered_count' => 0,
            ], 404);
        }

        Order::query()
            ->whereIn('id', $orders->pluck('id')->all())
            ->update(['guest_session_id' => $session->id]);

        return response()->json([
            'recovered' => true,
            'recovered_count' => $orders->count(),
            'message' => 'تم استرداد الطلبات بنجاح.',
        ]);
    }
}
