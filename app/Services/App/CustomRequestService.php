<?php

namespace App\Services\App;

use App\Models\AppProfile;
use App\Models\CustomMessage;
use App\Models\CustomOffer;
use App\Models\CustomRequest;
use App\Models\CustomRequestStore;
use App\Models\InAppNotification;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderSchedule;
use App\Models\Product;
use App\Models\Store;
use App\Services\VehiclePricingService;
use App\Services\App\VehicleRecommendationService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * «على كيفك» — the whole deal on the server:
 *  request → families (one store, or the nearest N) → chat + price cards (+ counters)
 *  → the customer accepts a card BY ID → a normal unpaid order is created at that price plus
 *  distance-based delivery → the usual payment page → paid order with the «طلب خاص» badge.
 * The agreed price never comes from chat text, and the family cannot change an accepted card.
 */
class CustomRequestService
{
    public const DEFAULTS = [
        'enabled' => true,
        'radius_km' => 15,
        'max_families' => 5,
        'min_lead_minutes' => 90,
        'max_days_ahead' => 14,
        'min_budget' => 30,
        'voice_max_seconds' => 60,
        'max_images' => 1,
        'offer_valid_minutes' => 30,
        'payment_hold_minutes' => 15,
        'max_offers_per_family' => 5,
        'request_ttl_minutes' => 120,
        'max_open_per_customer' => 3,
        'family_daily_limit' => 10,
        'over_budget_warn_percent' => 50,
    ];

    public const VOICE_AS_TEXT = 'صوتك صار ينكتب قدامك بدل ما ينرسل. حدّث الصفحة وجرّب مرة ثانية.';

    /** Wholesale needs more time on both sides than a meal for tonight. */
    public const BULK = ['min_lead_hours' => 24, 'max_days_ahead' => 60, 'request_ttl_hours' => 48, 'offer_valid_hours' => 24, 'max_open_per_customer' => 5];

    public const STORE_DEFAULTS = [
        'enabled' => true,
        'open_requests' => true,
        'min_amount' => null,
        'min_notice_minutes' => null,
        'daily_limit' => null,
    ];

    public function __construct(
        private readonly VehicleRecommendationService $vehicles,
        private readonly VehiclePricingService $pricing,
    ) {
    }

    public function settings(): array
    {
        $raw = DB::table('app_settings')->where('key', 'custom_orders')->value('value');
        $stored = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);

        return array_replace(self::DEFAULTS, is_array($stored) ? array_intersect_key($stored, self::DEFAULTS) : []);
    }

    public function saveSettings(array $values): array
    {
        $merged = array_replace($this->settings(), array_intersect_key($values, self::DEFAULTS));
        DB::table('app_settings')->updateOrInsert(
            ['key' => 'custom_orders'],
            ['value' => json_encode($merged, JSON_UNESCAPED_UNICODE), 'updated_at' => now(), 'created_at' => now()],
        );

        return $merged;
    }

    public function storeSettings(Store $store): array
    {
        $raw = $store->custom_orders ?? null;
        $stored = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);

        return array_replace(self::STORE_DEFAULTS, is_array($stored) ? array_intersect_key($stored, self::STORE_DEFAULTS) : []);
    }

    public function saveStoreSettings(Store $store, array $values): array
    {
        $merged = array_replace($this->storeSettings($store), array_intersect_key($values, self::STORE_DEFAULTS));
        $store->forceFill(['custom_orders' => json_encode($merged, JSON_UNESCAPED_UNICODE)])->save();

        return $merged;
    }

    // ───────────────────────── customer ─────────────────────────

    /** @param array{description:string,delivery_at:string,budget_min:numeric,budget_max:numeric,contact_phone:string,latitude:numeric,longitude:numeric,address?:array,city_id?:int|null,store_id?:int|null} $data */
    public function create(string $guestSessionId, ?int $userId, array $data, ?UploadedFile $image): CustomRequest
    {
        $settings = $this->settings();
        if (! $settings['enabled']) {
            throw ValidationException::withMessages(['request' => ['خدمة «على كيفك» متوقفة مؤقتاً.']]);
        }

        $deliveryAt = Carbon::parse($data['delivery_at']);
        $earliest = now()->addMinutes((int) $settings['min_lead_minutes'] - 2);
        if ($deliveryAt->lt($earliest)) {
            throw ValidationException::withMessages(['delivery_at' => ['لازم تعطي الأسرة '.$this->leadText((int) $settings['min_lead_minutes']).' على الأقل.']]);
        }
        if ($deliveryAt->gt(now()->addDays((int) $settings['max_days_ahead']))) {
            throw ValidationException::withMessages(['delivery_at' => ['أبعد موعد '.(int) $settings['max_days_ahead'].' يوم.']]);
        }
        $min = round((float) $data['budget_min'], 2);
        $max = round((float) $data['budget_max'], 2);
        if ($min < (float) $settings['min_budget'] || $max < $min) {
            throw ValidationException::withMessages(['budget_min' => ['اكتب الميزانية من وإلى بالريال (أقل شي '.(int) $settings['min_budget'].' ريال).']]);
        }
        $open = CustomRequest::query()->where('guest_session_id', $guestSessionId)->whereIn('status', ['open', 'agreed'])->count();
        if ($open >= (int) $settings['max_open_per_customer']) {
            throw ValidationException::withMessages(['request' => ['عندك '.$open.' طلبات مفتوحة. أنهِ واحد منها أول.']]);
        }

        $lat = (float) $data['latitude'];
        $lng = (float) $data['longitude'];
        $stores = $this->pickStores($settings, $lat, $lng, isset($data['store_id']) ? (int) $data['store_id'] : null, $min, $deliveryAt);
        if ($stores->isEmpty()) {
            throw ValidationException::withMessages(['request' => [isset($data['store_id'])
                ? 'هذي الأسرة ما تستقبل طلبات «على كيفك» حالياً.'
                : 'ما فيه أسر قريبة متاحة لطلبك الحين. جرّب موعد ثاني أو ميزانية أعلى.']]);
        }

        $imageUrl = $image ? $this->storeFile($image, 'custom-images') : null;

        return DB::transaction(function () use ($guestSessionId, $userId, $data, $deliveryAt, $min, $max, $lat, $lng, $stores, $imageUrl, $settings): CustomRequest {
            $request = CustomRequest::query()->create([
                'number' => $this->number(),
                'guest_session_id' => $guestSessionId,
                'user_id' => $userId,
                'contact_phone' => $data['contact_phone'],
                'description' => $this->mask(trim((string) $data['description'])),
                'image_url' => $imageUrl,
                'delivery_at' => $deliveryAt->utc(),
                'budget_min' => $min,
                'budget_max' => $max,
                'latitude' => $lat,
                'longitude' => $lng,
                'address' => $data['address'] ?? null,
                'city_id' => $data['city_id'] ?? null,
                'target_store_id' => $data['store_id'] ?? null,
                'status' => 'open',
                'expires_at' => now()->addMinutes((int) $settings['request_ttl_minutes']),
            ]);
            foreach ($stores as $row) {
                CustomRequestStore::query()->create([
                    'custom_request_id' => $request->id,
                    'store_id' => $row['store']->id,
                    'status' => 'invited',
                    'distance_km' => $row['distance'],
                    'added_by' => isset($data['store_id']) ? 'customer' : 'system',
                ]);
                $this->notifyFamily($row['store'], $request, 'طلب «على كيفك» جديد', 'عميل يبي: '.Str::limit($request->description, 80));
            }

            return $request;
        });
    }

    /**
     * «اطلب بالجملة»: products of one store with their quantities. The store answers with one price for all
     * of it, and the rest is the usual way: accept the card, pay inside Zad Sync, a normal order.
     */
    public function createBulk(string $guestSessionId, ?int $userId, array $data): CustomRequest
    {
        $store = Store::query()->with('productiveFamily')->findOrFail((int) $data['store_id']);
        if (! app(CashierBulkService::class)->online($store)) {
            throw ValidationException::withMessages(['request' => ['هذا المتجر ما يستقبل طلبات جملة حالياً.']]);
        }
        $deliveryAt = Carbon::parse($data['delivery_at']);
        if ($deliveryAt->lt(now()->addHours(self::BULK['min_lead_hours'])->subMinutes(2))) {
            throw ValidationException::withMessages(['delivery_at' => ['طلب الجملة يحتاج يوم على الأقل.']]);
        }
        if ($deliveryAt->gt(now()->addDays(self::BULK['max_days_ahead']))) {
            throw ValidationException::withMessages(['delivery_at' => ['أبعد موعد '.self::BULK['max_days_ahead'].' يوم.']]);
        }
        if (CustomRequest::query()->where('guest_session_id', $guestSessionId)->whereIn('status', ['open', 'agreed'])->count() >= self::BULK['max_open_per_customer']) {
            throw ValidationException::withMessages(['request' => ['عندك طلبات كثيرة مفتوحة. أنهِ واحد منها أول.']]);
        }
        $wanted = collect($data['bulk_items'])->pluck('quantity', 'product_id');
        $products = Product::query()->where('store_id', $store->id)->where('status', 'active')->onlineVisible()->whereIn('id', $wanted->keys())->get();
        if ($products->count() !== $wanted->count()) {
            throw ValidationException::withMessages(['bulk_items' => ['فيه منتج ما عاد متوفر. حدّث الصفحة واختر من جديد.']]);
        }
        $items = $products->map(fn (Product $p): array => ['product_id' => $p->id, 'name' => (string) $p->name_ar,
            'quantity' => (int) $wanted[$p->id], 'unit_price' => round((float) $p->price, 2)])->values()->all();
        $list = round(array_sum(array_map(fn (array $i): float => $i['quantity'] * $i['unit_price'], $items)), 2);
        $note = $this->mask(trim((string) ($data['description'] ?? '')));
        $lines = implode('، ', array_map(fn (array $i): string => $i['quantity'].' × '.$i['name'], $items));

        return DB::transaction(function () use ($guestSessionId, $userId, $data, $store, $deliveryAt, $items, $list, $note, $lines): CustomRequest {
            $request = CustomRequest::query()->create([
                'number' => $this->number(), 'guest_session_id' => $guestSessionId, 'user_id' => $userId,
                'contact_phone' => $data['contact_phone'],
                'description' => $lines.($note !== '' ? "\n".$note : ''),
                'bulk_items' => $items,
                'delivery_at' => $deliveryAt->utc(), 'budget_min' => $list, 'budget_max' => $list,
                'latitude' => (float) $data['latitude'], 'longitude' => (float) $data['longitude'],
                'address' => $data['address'] ?? null, 'city_id' => $data['city_id'] ?? null,
                'target_store_id' => $store->id, 'status' => 'open',
                'expires_at' => now()->addHours(self::BULK['request_ttl_hours']),
            ]);
            CustomRequestStore::query()->create(['custom_request_id' => $request->id, 'store_id' => $store->id, 'status' => 'invited',
                'distance_km' => $this->straightKm((float) $store->pickup_latitude, (float) $store->pickup_longitude, (float) $data['latitude'], (float) $data['longitude']),
                'added_by' => 'customer']);
            $this->notifyFamily($store, $request, 'طلب جملة جديد', Str::limit($lines, 90).'. رد عليه بالسعر.');

            return $request;
        });
    }

    public function cancelByCustomer(CustomRequest $request): CustomRequest
    {
        $this->refreshState($request);
        if (! in_array($request->status, ['open', 'agreed'], true) || ($request->order && $request->order->payment_status === Order::PAYMENT_PAID)) {
            throw ValidationException::withMessages(['request' => ['ما يمكن إلغاء هذا الطلب الحين.']]);
        }
        DB::transaction(function () use ($request): void {
            $request->forceFill(['status' => 'cancelled', 'closed_reason' => 'ألغاه العميل'])->save();
            CustomOffer::query()->where('custom_request_id', $request->id)->where('status', 'active')->update(['status' => 'withdrawn']);
            if ($request->order && $request->order->payment_status !== Order::PAYMENT_PAID) {
                $request->order->forceFill(['status' => Order::STATUS_CANCELLED])->save();
            }
            $this->system($request, null, 'ألغى العميل الطلب.');
        });

        return $request->fresh();
    }

    public function counter(CustomRequest $request, int $storeId, float $amount): CustomMessage
    {
        $this->refreshState($request);
        $this->assertOpen($request);
        $this->participant($request, $storeId);
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => ['اكتب سعر صحيح.']]);
        }

        return CustomMessage::query()->create([
            'custom_request_id' => $request->id,
            'store_id' => $storeId,
            'sender_role' => 'customer',
            'kind' => 'counter',
            'body' => 'ممكن '.$this->money($amount).' ريال؟',
            'amount' => round($amount, 2),
        ]);
    }

    /** The customer accepts a price card by its id; the server creates the unpaid order. */
    public function accept(CustomRequest $request, int $offerId): Order
    {
        $this->refreshState($request);
        if ($request->order_id !== null && $request->order && $request->order->status !== Order::STATUS_CANCELLED) {
            if ((int) $request->accepted_offer_id === $offerId) {
                return $request->order; // a retry: never a second order
            }
            throw ValidationException::withMessages(['offer' => ['اعتمدت عرض ثاني لهذا الطلب.']]);
        }
        $this->assertOpen($request);

        return DB::transaction(function () use ($request, $offerId): Order {
            $request = CustomRequest::query()->lockForUpdate()->findOrFail($request->id);
            $offer = CustomOffer::query()->lockForUpdate()
                ->where('custom_request_id', $request->id)->whereKey($offerId)->first();
            if ($offer === null || $offer->status !== 'active' || ($offer->expires_at && $offer->expires_at->isPast())) {
                throw ValidationException::withMessages(['offer' => ['هذا العرض انتهى أو تغيّر. اطلب من الأسرة عرض جديد.']]);
            }
            $participant = $this->participant($request, (int) $offer->store_id);
            if (in_array($participant->status, ['declined', 'removed'], true)) {
                throw ValidationException::withMessages(['offer' => ['هذي الأسرة ما عادت ضمن الطلب.']]);
            }
            $store = Store::query()->findOrFail($offer->store_id);
            [$distance, $fee, $vehicle] = $this->delivery($store, $request);
            $price = round((float) $offer->price, 2);

            $order = Order::query()->create([
                'number' => $this->orderNumber(),
                'customer_id' => null,
                'guest_session_id' => $request->guest_session_id,
                'checkout_request_id' => (string) Str::uuid(),
                'contact_phone' => $request->contact_phone,
                'contact_verification_state' => 'verified',
                'store_id' => $store->id,
                'city_id' => $request->city_id ?? $store->city_id,
                'status' => Order::STATUS_PENDING,
                'payment_status' => Order::PAYMENT_UNPAID,
                'fulfillment_mode' => Order::FULFILLMENT_LIVE_PREPARATION,
                'subtotal' => $price,
                'delivery_fee' => $fee,
                'discount' => 0,
                'tax' => 0,
                'total' => round($price + $fee, 2),
                'delivery_address' => $request->address ?? ['label' => 'موقع العميل'],
                'delivery_distance_km' => $distance,
                'delivery_latitude' => $request->latitude,
                'delivery_longitude' => $request->longitude,
                'pickup_address' => $store->pickup_address,
                'pickup_latitude' => $store->pickup_latitude,
                'pickup_longitude' => $store->pickup_longitude,
                'notes' => ($request->isBulk() ? 'طلب جملة ' : 'طلب خاص «على كيفك» ').$request->number.': '.Str::limit($request->description, 900),
                'package_size' => $request->isBulk() ? 'large' : 'medium',
                'recommended_vehicle_type' => $vehicle,
            ]);
            if (\Illuminate\Support\Facades\Schema::hasColumn('orders', 'custom_request_id')) {
                $order->forceFill(['custom_request_id' => $request->id])->save();
            }
            OrderItem::query()->create([
                'order_id' => $order->id,
                'product_id' => null,
                'product_name' => ($request->isBulk() ? 'طلب جملة: ' : 'طلب خاص: ').Str::limit($request->description, 70),
                'preparation_mode' => Product::PREPARATION_MADE_TO_ORDER,
                'quantity' => 1,
                'unit_price' => $price,
                'total' => $price,
            ]);
            OrderSchedule::query()->create([
                'order_id' => $order->id,
                'delivery_at' => $request->delivery_at,
                'occasion' => $request->isBulk() ? 'طلب جملة' : 'طلب خاص «على كيفك»',
                'family_status' => 'confirmed', // the time was agreed in the price card
                'decided_at' => now(),
            ]);

            $offer->forceFill(['status' => 'accepted', 'accepted_at' => now()])->save();
            CustomOffer::query()->where('custom_request_id', $request->id)->where('id', '<>', $offer->id)
                ->where('status', 'active')->update(['status' => 'expired']);
            CustomRequestStore::query()->where('custom_request_id', $request->id)->where('store_id', $store->id)->update(['status' => 'chosen']);
            CustomRequestStore::query()->where('custom_request_id', $request->id)->where('store_id', '<>', $store->id)
                ->whereNotIn('status', ['declined', 'removed'])->update(['status' => 'lost']);
            $request->forceFill(['status' => 'agreed', 'accepted_offer_id' => $offer->id, 'order_id' => $order->id])->save();

            CustomMessage::query()->create([
                'custom_request_id' => $request->id,
                'store_id' => $store->id,
                'sender_role' => 'system',
                'kind' => 'invoice',
                'body' => 'اعتمد العميل عرض '.$this->money($price).' ر.س — السعر صار مقفول.',
                'amount' => round($price + $fee, 2),
                'offer_id' => $offer->id,
            ]);

            return $order->fresh(['items', 'store', 'schedule']);
        });
    }

    // ───────────────────────── family ─────────────────────────

    public function offer(CustomRequest $request, Store $store, float $price, ?string $note, ?int $userId): CustomOffer
    {
        $this->refreshState($request);
        $this->assertOpen($request);
        $participant = $this->participant($request, $store->id);
        if (in_array($participant->status, ['declined', 'removed', 'lost'], true)) {
            throw ValidationException::withMessages(['offer' => ['ما تقدر ترسل عرض لهذا الطلب.']]);
        }
        $settings = $this->settings();
        $count = CustomOffer::query()->where('custom_request_id', $request->id)->where('store_id', $store->id)->count();
        if ($count >= (int) $settings['max_offers_per_family']) {
            throw ValidationException::withMessages(['price' => ['وصلت الحد ('.(int) $settings['max_offers_per_family'].' عروض) لهذا الطلب.']]);
        }
        if ($price <= 0 || $price > 100000) {
            throw ValidationException::withMessages(['price' => ['اكتب سعر صحيح.']]);
        }
        $storeSettings = $this->storeSettings($store);
        if (is_numeric($storeSettings['min_amount']) && $price < (float) $storeSettings['min_amount']) {
            throw ValidationException::withMessages(['price' => ['أقل مبلغ عندك '.$this->money((float) $storeSettings['min_amount']).' ريال.']]);
        }

        return DB::transaction(function () use ($request, $store, $price, $note, $userId, $participant, $settings): CustomOffer {
            CustomOffer::query()->where('custom_request_id', $request->id)->where('store_id', $store->id)
                ->where('status', 'active')->update(['status' => 'superseded']);
            $offer = CustomOffer::query()->create([
                'custom_request_id' => $request->id,
                'store_id' => $store->id,
                'price' => round($price, 2),
                'note' => $note !== null ? $this->mask(Str::limit(trim($note), 290, '')) : null,
                'status' => 'active',
                'expires_at' => $request->isBulk() ? now()->addHours(self::BULK['offer_valid_hours']) : now()->addMinutes((int) $settings['offer_valid_minutes']),
                'created_by_user_id' => $userId,
            ]);
            $participant->forceFill(['status' => 'offered'])->save();
            CustomMessage::query()->create([
                'custom_request_id' => $request->id,
                'store_id' => $store->id,
                'sender_role' => 'family',
                'kind' => 'offer',
                'body' => $offer->note,
                'amount' => $offer->price,
                'offer_id' => $offer->id,
                'sender_user_id' => $userId,
            ]);
            // An offer keeps the request alive while the customer decides.
            $validUntil = $offer->expires_at;
            if ($request->expires_at === null || $request->expires_at->lt($validUntil)) {
                $request->forceFill(['expires_at' => $validUntil])->save();
            }
            $this->notifyCustomer($request, 'وصلك عرض سعر', $store->name_ar.': '.$this->money((float) $offer->price).' ر.س لطلب '.$request->label().'.');

            return $offer;
        });
    }

    public function decline(CustomRequest $request, Store $store, string $reason): void
    {
        $participant = $this->participant($request, $store->id);
        DB::transaction(function () use ($request, $store, $reason, $participant): void {
            $participant->forceFill(['status' => 'declined', 'decline_reason' => Str::limit(trim($reason), 290, '')])->save();
            CustomOffer::query()->where('custom_request_id', $request->id)->where('store_id', $store->id)
                ->where('status', 'active')->update(['status' => 'withdrawn']);
            $this->system($request, $store->id, 'اعتذرت الأسرة: '.Str::limit(trim($reason), 120));
        });
    }

    // ───────────────────────── chat ─────────────────────────

    public function message(CustomRequest $request, int $storeId, string $role, ?string $body, ?UploadedFile $voice, ?int $voiceSeconds, ?int $userId): CustomMessage
    {
        // The customer's voice is written down in the app: audio could carry a phone number nobody can hide.
        if ($role === 'customer' && $voice !== null) {
            throw ValidationException::withMessages(['voice' => [self::VOICE_AS_TEXT]]);
        }
        $this->refreshState($request);
        $participant = $this->participant($request, $storeId);
        if (! $this->chatOpen($request, $participant)) {
            throw ValidationException::withMessages(['body' => ['المحادثة مقفلة.']]);
        }
        $text = $body !== null ? trim($body) : '';
        if ($text === '' && $voice === null) {
            throw ValidationException::withMessages(['body' => ['اكتب رسالة أو سجّل صوتك.']]);
        }

        return CustomMessage::query()->create([
            'custom_request_id' => $request->id,
            'store_id' => $storeId,
            'sender_role' => $role,
            'kind' => $voice ? 'voice' : 'text',
            'body' => $text === '' ? null : $this->mask(Str::limit($text, 500, '')),
            'voice_url' => $voice ? $this->storeFile($voice, 'custom-voice') : null,
            'voice_seconds' => $voice ? $voiceSeconds : null,
            'sender_user_id' => $userId,
        ]);
    }

    /** The chat stays open until the order is delivered or the request closes. */
    public function chatOpen(CustomRequest $request, CustomRequestStore $participant): bool
    {
        if (in_array($participant->status, ['declined', 'removed', 'lost'], true)) {
            return false;
        }
        if (in_array($request->status, ['expired', 'cancelled', 'closed'], true)) {
            return false;
        }
        $order = $request->order;

        return $order === null || ! in_array($order->status, [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED, Order::STATUS_CANCELLED, Order::STATUS_REJECTED], true);
    }

    /** Phone numbers, links and «واتساب» are hidden so the deal stays inside Zad Sync. */
    public function mask(string $text): string
    {
        $digits = strtr($text, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
        $digits = preg_replace('/(?<!\d)(?:\+?\d[\s\-]?){9,}(?!\d)/u', '••••••', $digits) ?? $digits;
        $digits = preg_replace('~(https?://\S+|www\.\S+|\b\S+\.(com|net|org|sa|me|ly|link)\b\S*)~iu', '••••', $digits) ?? $digits;
        $digits = preg_replace('/(واتس\s*اب|واتساب|واتس|وتساب|whats\s*app|wa\.me|سناب|snap|تلقرام|تيليجرام|telegram|انستا|instagram)/iu', '••••', $digits) ?? $digits;

        return $this->maskSpokenNumbers($digits);
    }

    /**
     * Speech-to-text may write a phone number as words («صفر خمسة خمسة…») or in scattered digits, so a
     * run of number tokens as long as a phone number is hidden too. Prices, dates and «لـ 12 شخص» stay.
     */
    private function maskSpokenNumbers(string $text): string
    {
        $word = '/^و?(?:صفر|زيرو|واحد|واحده|وحده|اثنين|اثنان|ثنين|اتنين|تنين|(?:ثلاث|تلات|اربع|خمس|ست|سبع|ثمان|تمان|تسع|عشر)(?:ه|يه|ي)?|عشرين|(?:ثلاث|تلات|اربع|خمس|ست|سبع|ثمان|تمان|تسع)ين|(?:ثلاث|تلات|اربع|خمس|ست|سبع|ثمان|تمان|تسع)?(?:ميه|مئه|مائه)|ميتين|مئتين|zero|one|two|three|four|five|six|seven|eight|nine)$/iu';
        $out = [];
        $run = [];
        $count = 0;
        $words = 0;
        $flush = function () use (&$out, &$run, &$count, &$words): void {
            if ($count >= ($words > 0 ? 7 : 9)) {
                $out[] = '••••••';
                $tail = end($run);
                $out[] = is_string($tail) && trim($tail) === '' ? $tail : '';
            } else {
                array_push($out, ...$run);
            }
            $run = [];
            $count = $words = 0;
        };
        foreach (preg_split('/(\s+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text] as $token) {
            if (trim($token) === '') {
                $run === [] ? $out[] = $token : $run[] = $token;

                continue;
            }
            $bare = strtr(preg_replace('/[\-.,،_()+*]+/u', '', $token) ?? $token, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه']);
            if (ctype_digit($bare) && ! preg_match('/^\d+\.\d{1,2}$/', $token)) {
                $count += strlen($bare);
            } elseif (preg_match($word, $bare)) {
                $count++;
                $words++;
            } elseif ($run === [] || $bare !== 'و') {
                $flush();
                $out[] = $token;

                continue;
            }
            $run[] = $token;
        }
        $flush();

        return implode('', $out);
    }

    // ───────────────────────── reads ─────────────────────────

    /** Status that also reflects time passing and payment, without a scheduler. */
    public function refreshState(CustomRequest $request): void
    {
        $request->loadMissing('order');
        if ($request->status === 'agreed' && $request->order?->payment_status === Order::PAYMENT_PAID) {
            $request->forceFill(['status' => 'paid'])->save();
            $this->system($request, $request->order->store_id, 'تم الدفع — الطلب '.$request->order->number.' صار طلب رسمي.');
            $this->notifyFamily(Store::query()->find($request->order->store_id), $request, 'تم الدفع لطلب '.$request->label(), 'الطلب '.$request->order->number.' مدفوع. جهّزه في موعده.');

            return;
        }
        if ($request->status === 'open') {
            CustomOffer::query()->where('custom_request_id', $request->id)->where('status', 'active')
                ->where('expires_at', '<', now())->update(['status' => 'expired']);
            $active = CustomOffer::query()->where('custom_request_id', $request->id)->where('status', 'active')->exists();
            if (! $active && $request->expires_at && $request->expires_at->isPast()) {
                $request->forceFill(['status' => 'expired', 'closed_reason' => 'ما وصل عرض في الوقت'])->save();
            }
        }
    }

    public function participant(CustomRequest $request, int $storeId): CustomRequestStore
    {
        $participant = CustomRequestStore::query()->where('custom_request_id', $request->id)->where('store_id', $storeId)->first();
        if ($participant === null) {
            abort(404, 'هذي الأسرة مو ضمن الطلب.');
        }

        return $participant;
    }

    public function customerPayload(CustomRequest $request): array
    {
        $this->refreshState($request);
        $request->load(['participants.store', 'order']);
        $offers = CustomOffer::query()->where('custom_request_id', $request->id)->orderByDesc('id')->get()->groupBy('store_id');
        $last = CustomMessage::query()->where('custom_request_id', $request->id)->orderByDesc('id')->get()->groupBy('store_id');
        $settings = $this->settings();

        return $this->basePayload($request) + [
            'threads' => $request->participants->map(function (CustomRequestStore $p) use ($offers, $last, $request, $settings): array {
                $active = $offers->get($p->store_id)?->firstWhere('status', 'active') ?? $offers->get($p->store_id)?->firstWhere('status', 'accepted');
                $latest = $last->get($p->store_id)?->first();
                $unread = $last->get($p->store_id)?->filter(fn (CustomMessage $m) => $m->sender_role !== 'customer'
                    && ($p->customer_read_at === null || $m->created_at->gt($p->customer_read_at)))->count() ?? 0;

                return [
                    'store_id' => $p->store_id,
                    'store_name' => $p->store?->name_ar,
                    'store_logo_url' => $this->url($p->store?->logo_path),
                    'status' => $p->status,
                    'decline_reason' => $p->decline_reason,
                    'distance_km' => $p->distance_km,
                    'chat_open' => $this->chatOpen($request, $p),
                    'unread' => $unread,
                    'offer' => $active ? $this->offerPayload($active, $request, $settings) : null,
                    // Shown under the price card: the invoice adds this to the agreed price.
                    'delivery_fee' => $active && $p->store ? $this->delivery($p->store, $request)[1] : null,
                    'last_message' => $latest ? $this->preview($latest) : null,
                    'last_at' => $latest?->created_at?->toIso8601String(),
                ];
            })->sortByDesc('last_at')->values()->all(),
        ];
    }

    public function familyPayload(CustomRequest $request, Store $store): array
    {
        $this->refreshState($request);
        $participant = $this->participant($request, $store->id);
        $offer = CustomOffer::query()->where('custom_request_id', $request->id)->where('store_id', $store->id)
            ->whereIn('status', ['active', 'accepted'])->orderByDesc('id')->first();
        $commission = $this->commissionPercent($store);
        $base = $this->basePayload($request);
        unset($base['contact_phone'], $base['address'], $base['latitude'], $base['longitude'], $base['refund_due']);

        return $base + [
            'my_status' => $participant->status,
            'distance_km' => $participant->distance_km,
            'chat_open' => $this->chatOpen($request, $participant),
            'offer' => $offer ? $this->offerPayload($offer, $request, $this->settings()) : null,
            'offers_left' => max(0, (int) $this->settings()['max_offers_per_family']
                - CustomOffer::query()->where('custom_request_id', $request->id)->where('store_id', $store->id)->count()),
            'commission_percent' => $commission,
        ];
    }

    public function messagesPayload(CustomRequest $request, int $storeId): array
    {
        return CustomMessage::query()->where('custom_request_id', $request->id)
            ->where(fn ($q) => $q->where('store_id', $storeId)->orWhereNull('store_id'))
            ->orderBy('id')->limit(400)->get()
            ->map(fn (CustomMessage $m): array => [
                'id' => $m->id,
                'sender_role' => $m->sender_role,
                'kind' => $m->kind,
                'body' => $m->body,
                'amount' => $m->amount !== null ? (float) $m->amount : null,
                'voice_url' => $m->voice_url,
                'voice_seconds' => $m->voice_seconds,
                'offer_id' => $m->offer_id,
                'created_at' => $m->created_at?->toIso8601String(),
            ])->all();
    }

    public function commissionPercent(Store $store): float
    {
        try {
            $plan = app(FamilyStorefrontService::class)->catalogEntitlement($store->productiveFamily)['plan'] ?? 'free';
            $pct = \App\Models\FamilyStorePlan::query()->where('code', $plan)->value('commission_percent');
            if ($pct !== null) {
                return (float) $pct;
            }
        } catch (Throwable) {
        }
        $raw = DB::table('app_settings')->where('key', 'settlements.family_commission_percentage')->value('value');

        return is_numeric($raw) ? (float) $raw : (float) (json_decode((string) $raw, true) ?? 0);
    }

    // ───────────────────────── helpers ─────────────────────────

    private function basePayload(CustomRequest $request): array
    {
        return [
            'id' => $request->id,
            'number' => $request->number,
            'status' => $request->status,
            'description' => $request->description,
            // Wholesale: products, quantities and their usual prices; the store answers with one price.
            'bulk_items' => $request->bulk_items,
            'voice_url' => $request->voice_url,
            'voice_seconds' => $request->voice_seconds,
            'image_url' => $request->image_url,
            'delivery_at' => $request->delivery_at?->toIso8601String(),
            'budget_min' => (float) $request->budget_min,
            'budget_max' => (float) $request->budget_max,
            'contact_phone' => $request->contact_phone,
            'address' => $request->address,
            'latitude' => $request->latitude,
            'longitude' => $request->longitude,
            'is_open_request' => $request->target_store_id === null,
            'expires_at' => $request->expires_at?->toIso8601String(),
            'external_driver' => $request->external_driver ? ['name' => $request->external_driver['name'] ?? null, 'phone' => $request->external_driver['phone'] ?? null] : null,
            'refund_due' => collect((array) ($request->price_adjustments ?? []))->where('type', 'refund')->map(fn ($a) => ['amount' => $a['amount'] ?? 0, 'status' => $a['status'] ?? 'pending'])->values()->all(),
            'order' => $request->order ? [
                'id' => $request->order->id,
                'number' => $request->order->number,
                'status' => $request->order->status,
                'payment_status' => $request->order->payment_status,
                'subtotal' => (float) $request->order->subtotal,
                'delivery_fee' => (float) $request->order->delivery_fee,
                'total' => (float) $request->order->total,
            ] : null,
            'created_at' => $request->created_at?->toIso8601String(),
        ];
    }

    private function offerPayload(CustomOffer $offer, CustomRequest $request, array $settings): array
    {
        $over = (float) $request->budget_max > 0 ? ((float) $offer->price - (float) $request->budget_max) / (float) $request->budget_max * 100 : 0;

        return [
            'id' => $offer->id,
            'price' => (float) $offer->price,
            'note' => $offer->note,
            'status' => $offer->status,
            'expires_at' => $offer->expires_at?->toIso8601String(),
            'over_budget' => $over > (float) $settings['over_budget_warn_percent'],
        ];
    }

    private function preview(CustomMessage $m): string
    {
        return match ($m->kind) {
            'voice' => '🎙 رسالة صوتية',
            'offer' => 'عرض سعر: '.$this->money((float) $m->amount).' ر.س',
            'counter' => 'اقتراح سعر: '.$this->money((float) $m->amount).' ر.س',
            default => Str::limit((string) $m->body, 60),
        };
    }

    /** @return Collection<int, array{store: Store, distance: float}> */
    private function pickStores(array $settings, float $lat, float $lng, ?int $storeId, float $budgetMin, Carbon $deliveryAt): Collection
    {
        $query = Store::query()->whereNull('deleted_at')->where('status', 'active')
            ->whereNotNull('pickup_latitude')->whereNotNull('pickup_longitude');
        if ($storeId !== null) {
            $query->whereKey($storeId);
        }
        $today = CustomRequestStore::query()->where('created_at', '>=', now()->startOfDay())
            ->selectRaw('store_id, count(*) as c')->groupBy('store_id')->pluck('c', 'store_id');

        return $query->get()->map(function (Store $store) use ($lat, $lng): array {
            return ['store' => $store, 'distance' => $this->straightKm((float) $store->pickup_latitude, (float) $store->pickup_longitude, $lat, $lng)];
        })->filter(function (array $row) use ($settings, $storeId, $today, $deliveryAt): bool {
            $s = $this->storeSettings($row['store']);
            if (! $s['enabled'] || ($storeId === null && ! $s['open_requests'])) {
                return false;
            }
            if ($storeId === null && $row['distance'] > (float) $settings['radius_km']) {
                return false;
            }
            if (is_numeric($s['min_notice_minutes']) && $deliveryAt->lt(now()->addMinutes((int) $s['min_notice_minutes']))) {
                return false;
            }
            $limit = is_numeric($s['daily_limit']) ? (int) $s['daily_limit'] : (int) $settings['family_daily_limit'];

            return (int) ($today[$row['store']->id] ?? 0) < $limit;
        })->sortBy('distance')->take($storeId !== null ? 1 : (int) $settings['max_families'])->values();
    }

    /** @return array{0: float, 1: float, 2: string} distance km, delivery fee, vehicle */
    public function delivery(Store $store, CustomRequest $request): array
    {
        $distance = max(0.5, $this->straightKm((float) $store->pickup_latitude, (float) $store->pickup_longitude, (float) $request->latitude, (float) $request->longitude));
        try {
            if ((bool) config('zad_routing.enabled', false)) {
                $distance = app(\App\Services\HeiGitRoutingService::class)->distanceKm(
                    (float) $store->pickup_latitude, (float) $store->pickup_longitude, (float) $request->latitude, (float) $request->longitude,
                );
            }
        } catch (Throwable $exception) {
            report($exception);
        }
        $vehicle = $this->vehicles->recommend($request->isBulk() ? 'large' : 'medium', $distance);
        $cityId = $request->city_id ?? $store->city_id;
        $fee = $this->pricing->quote($cityId !== null ? (int) $cityId : null, $vehicle, $distance);

        return [round($distance, 2), $fee, $vehicle];
    }

    private function straightKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371.0088;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return round($r * 2 * atan2(sqrt($a), sqrt(1 - $a)), 2);
    }

    private function assertOpen(CustomRequest $request): void
    {
        if ($request->status !== 'open') {
            throw ValidationException::withMessages(['request' => [match ($request->status) {
                'expired' => 'انتهت مدة الطلب.',
                'cancelled' => 'الطلب ملغي.',
                'closed' => 'الإدارة قفلت الطلب.',
                default => 'تم الاتفاق على عرض لهذا الطلب.',
            }]]);
        }
    }

    public function system(CustomRequest $request, ?int $storeId, string $body, string $role = 'system'): void
    {
        CustomMessage::query()->create([
            'custom_request_id' => $request->id,
            'store_id' => $storeId,
            'sender_role' => $role,
            'kind' => 'system',
            'body' => $body,
        ]);
    }

    public function notifyFamily(?Store $store, CustomRequest $request, string $title, string $body): void
    {
        if ($store === null) {
            return;
        }
        try {
            $userIds = AppProfile::query()->where('productive_family_id', $store->productive_family_id)->pluck('user_id');
            foreach ($userIds as $userId) {
                InAppNotification::query()->firstOrCreate(
                    ['idempotency_key' => hash('sha256', 'custom|'.$request->id.'|'.$store->id.'|'.$userId.'|'.$title.'|'.$body)],
                    ['user_id' => $userId, 'type' => 'transactional', 'title' => $title, 'body' => $body,
                        'action_url' => '/family/custom-requests/'.$request->id, 'data' => ['custom_request_id' => $request->id]],
                );
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function notifyCustomer(CustomRequest $request, string $title, string $body): void
    {
        try {
            InAppNotification::query()->firstOrCreate(
                ['idempotency_key' => hash('sha256', 'custom-customer|'.$request->id.'|'.$title.'|'.$body)],
                ['guest_session_id' => $request->guest_session_id, 'type' => 'transactional', 'title' => $title, 'body' => $body,
                    'action_url' => '/custom-requests/'.$request->id, 'data' => ['custom_request_id' => $request->id]],
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function storeFile(UploadedFile $file, string $folder): string
    {
        // Photos: the real type, not the name. An iPhone may send PNG bytes named «IMG.heic»,
        // and that name would be stored as a raw file no browser can show.
        $ext = strtolower($folder === 'custom-images'
            ? ($file->extension() ?: 'jpg')
            : ($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin'));
        $name = Str::uuid()->toString().'.'.$ext;
        $path = Storage::disk('public')->putFileAs($folder.'/'.now()->format('Y-m'), $file, $name);
        if (! is_string($path) || $path === '') {
            throw ValidationException::withMessages(['file' => ['تعذر حفظ الملف.']]);
        }

        return Storage::disk('public')->url($path);
    }

    private function url(?string $path): ?string
    {
        if (! is_string($path) || $path === '') {
            return null;
        }

        return filter_var($path, FILTER_VALIDATE_URL) ? $path : Storage::disk('public')->url(ltrim($path, '/'));
    }

    private function number(): string
    {
        do {
            $number = 'KEF-'.now()->format('ymd').'-'.Str::upper(Str::random(5));
        } while (CustomRequest::query()->where('number', $number)->exists());

        return $number;
    }

    private function orderNumber(): string
    {
        do {
            $number = 'ZADSYNC-'.now()->format('ymd').'-'.Str::upper(Str::random(6));
        } while (Order::withTrashed()->where('number', $number)->exists());

        return $number;
    }

    private function money(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    private function leadText(int $minutes): string
    {
        return $minutes === 90 ? 'ساعة ونص' : $minutes.' دقيقة';
    }
}
