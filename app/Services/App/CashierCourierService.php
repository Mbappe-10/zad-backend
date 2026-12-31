<?php

namespace App\Services\App;

use App\Models\CashierCourierJob;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\SaleReceipt;
use App\Models\Store;
use App\Services\DeliveryOperationsService;
use App\Services\DeliveryVerificationService;
use App\Services\HeiGitRoutingService;
use App\Services\VehiclePricingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * «مندوب زاد سينك» from the cashier: an ordinary order for the courier, from the shop to the customer, at the same
 * price per kilometre as the market. Only the ride is in it; the goods stay between the shop and its customer.
 */
class CashierCourierService
{
    public const KIND = 'courier';

    public const FEATURE = 'cashier_courier';

    public const SIZES = ['small', 'medium', 'large'];

    /** Before a courier takes it, the shop itself may cancel. */
    private const CANCELLABLE = [Order::STATUS_PREPARING, Order::STATUS_READY];

    public function __construct(
        private readonly ShopWalletService $wallets,
        private readonly VehicleRecommendationService $vehicles,
        private readonly VehiclePricingService $pricing,
        private readonly FeatureRollout $rollout,
    ) {}

    public function open(Store $store): bool
    {
        return ShopWalletService::ready() && $this->rollout->on(self::FEATURE, $store);
    }

    /** The wallet and past rides stay visible after the feature is closed. */
    public function usable(Store $store): bool
    {
        return ShopWalletService::ready() && ($this->open($store) || CashierCourierJob::query()->where('store_id', $store->id)->exists()
            || \App\Models\WalletTopup::query()->where('store_id', $store->id)->exists());
    }

    /** @return array{distance_km: float, price: float, vehicle: string} */
    public function quote(Store $store, float $lat, float $lng, string $size): array
    {
        abort_if($store->pickup_latitude === null || $store->pickup_longitude === null, 422, 'حدد موقع محلك أول من «محفظتي والمناديب».');
        $from = [(float) $store->pickup_latitude, (float) $store->pickup_longitude];
        $distance = max(0.5, self::straightKm($from[0], $from[1], $lat, $lng));
        if ((bool) config('zad_routing.enabled', false)) {
            try {
                $distance = max(0.5, app(HeiGitRoutingService::class)->distanceKm($from[0], $from[1], $lat, $lng));
            } catch (Throwable $e) {
                report($e); // the straight line stands
            }
        }
        $limit = app(PlatformOperationGate::class)->number('delivery', 'carMaximumDistanceKm', 60);
        abort_if($distance > $limit, 422, 'العميل بعيد: '.round($distance, 1).' كم، والحد '.$limit.' كم.');
        $vehicle = $this->vehicles->recommend($size, $distance);
        $price = $this->pricing->quote($store->city_id !== null ? (int) $store->city_id : null, $vehicle, $distance);
        abort_if($price <= 0, 422, 'سعر التوصيل ما انضبط في زاد سينك. تواصل مع الدعم.');

        return ['distance_km' => round($distance, 2), 'price' => $price, 'vehicle' => $vehicle];
    }

    /**
     * Runs inside the sale's own transaction: no ride without the sale, and no sale that promised a ride it could not pay for.
     *
     * @param  array{latitude: float, longitude: float, size: string, note: ?string, expected_price: float, ready_in: int, customer_fee: float, phone: string, name: ?string}  $d
     * @param  array{distance_km: float, price: float, vehicle: string}  $quote
     */
    public function create(Store $store, SaleReceipt $receipt, array $d, array $quote, ?int $userId): CashierCourierJob
    {
        $pieces = collect($receipt->items ?? [])->reject(fn ($i) => ! empty($i['delivery']));
        $order = new Order([
            'number' => $this->number(), 'store_id' => $store->id, 'city_id' => $store->city_id,
            'checkout_request_id' => (string) Str::uuid(), 'contact_phone' => $d['phone'], 'contact_verification_state' => 'verified',
            'status' => Order::STATUS_PREPARING, 'payment_status' => Order::PAYMENT_PAID, 'fulfillment_mode' => Order::FULFILLMENT_READY_NOW,
            'subtotal' => 0, 'delivery_fee' => $quote['price'], 'discount' => 0, 'tax' => 0, 'total' => $quote['price'],
            'delivery_address' => ['label' => trim(($d['name'] ?? '') ?: 'موقع العميل'), 'details' => $d['note']],
            'delivery_distance_km' => $quote['distance_km'], 'delivery_latitude' => $d['latitude'], 'delivery_longitude' => $d['longitude'],
            'pickup_address' => $store->pickup_address, 'pickup_latitude' => $store->pickup_latitude, 'pickup_longitude' => $store->pickup_longitude,
            'notes' => 'توصيل من كاشير «'.$store->name_ar.'»، فاتورة '.$receipt->number.'. المحل حاسب عميله، والمندوب ما يستلم مبلغ.',
            'driver_notes' => $d['note'], 'package_size' => $d['size'], 'recommended_vehicle_type' => $quote['vehicle'],
            'accepted_at' => now(), 'preparing_at' => now(),
        ]);
        $order->forceFill(['kind' => self::KIND])->save();
        OrderItem::query()->create(['order_id' => $order->id, 'product_id' => null, 'quantity' => 1, 'unit_price' => 0, 'total' => 0,
            'preparation_mode' => \App\Models\Product::PREPARATION_READY_STOCK,
            'product_name' => Str::limit('من المحل: '.$pieces->map(fn ($i) => $i['quantity'].'× '.$i['name'])->implode('، '), 170)]);

        $wallet = $this->wallets->wallet($store);
        $job = CashierCourierJob::query()->create(['store_id' => $store->id, 'order_id' => $order->id, 'sale_receipt_id' => $receipt->id, 'wallet_id' => $wallet->id,
            'public_token' => Str::random(40), 'recipient_name' => $d['name'], 'cost' => $quote['price'], 'customer_fee' => $d['customer_fee'],
            'ready_at' => now()->addMinutes($d['ready_in'])]);
        $job->update(['from_deposit' => $this->wallets->pay($wallet, $quote['price'], 'مندوب زاد سينك للطلب '.$order->number, $job, $userId)]);

        return $job;
    }

    /** Offered to the couriers: now, or by the minute command when the time the shop gave has come. */
    public function release(CashierCourierJob $job, ?int $userId = null): void
    {
        DB::transaction(function () use ($job, $userId): void {
            $order = Order::query()->lockForUpdate()->find($job->order_id);
            if ($order !== null && $order->status === Order::STATUS_PREPARING) {
                app(DeliveryOperationsService::class)->transition($order, Order::STATUS_READY, 'الطلب جاهز في المحل.', $userId);
            }
        });
    }

    public function releaseDue(): int
    {
        if (! ShopWalletService::ready()) {
            return 0;
        }
        $due = CashierCourierJob::query()->where('ready_at', '<=', now())->where('created_at', '>=', now()->subDay())
            ->whereHas('order', fn ($q) => $q->where('status', Order::STATUS_PREPARING))->limit(100)->get();
        $due->each(fn (CashierCourierJob $j) => $this->release($j));

        return $due->count();
    }

    public function cancel(CashierCourierJob $job, ?int $userId): void
    {
        DB::transaction(function () use ($job, $userId): void {
            $order = Order::query()->lockForUpdate()->findOrFail($job->order_id);
            abort_unless(in_array($order->status, self::CANCELLABLE, true) && $order->driver_id === null, 422,
                'المندوب قبل المهمة. للإلغاء الحين تواصل مع الدعم.');
            app(DeliveryOperationsService::class)->transition($order, Order::STATUS_CANCELLED, 'ألغى المحل طلب المندوب.', $userId);
        });
        $this->orderCancelled($job->order()->firstOrFail(), $userId);
    }

    /** Whoever cancelled it, the shop's money comes back once. */
    public function orderCancelled(Order $order, ?int $userId = null): void
    {
        $job = CashierCourierJob::query()->where('order_id', $order->id)->first();
        if ($job !== null && in_array($order->status, Order::cancelledStatuses(), true)) {
            $this->wallets->refund($job, $userId);
        }
    }

    public function jobs(Store $store): array
    {
        return CashierCourierJob::query()->with('order.driver')->where('store_id', $store->id)->latest('id')->limit(40)->get()
            ->map(fn (CashierCourierJob $j) => $this->payload($j))->all();
    }

    public function payload(CashierCourierJob $j): array
    {
        $o = $j->order;
        $driver = $o->driver;

        return ['id' => $j->id, 'number' => $o->number, 'status' => $o->status, 'status_label' => self::label($o), 'recipient_name' => $j->recipient_name,
            'phone' => $o->contact_phone, 'cost' => (float) $j->cost, 'distance_km' => (float) $o->delivery_distance_km,
            'driver' => $driver ? ['name' => $driver->name, 'phone' => $driver->phone] : null,
            'can_cancel' => in_array($o->status, self::CANCELLABLE, true) && $driver === null,
            'can_release' => $o->status === Order::STATUS_PREPARING, 'refunded' => $j->refunded_at !== null,
            'ready_at' => $j->ready_at?->toISOString(), 'track_url' => self::trackUrl($j), 'at' => $j->created_at?->toISOString()];
    }

    /** What the person who receives it sees: where it is, and the code he gives the courier at the door. */
    public function track(string $token): array
    {
        $job = CashierCourierJob::query()->with(['order.driver', 'store'])->where('public_token', $token)->firstOrFail();
        $o = $job->order;
        $code = $o->status === Order::STATUS_DELIVERING ? app(DeliveryVerificationService::class)->customerPayload($o)['code'] : null;

        return ['store' => $job->store->name_ar, 'number' => $o->number, 'status' => $o->status, 'label' => self::label($o), 'code' => $code,
            'driver' => $o->isRunning() && $o->driver ? ['name' => $o->driver->name, 'phone' => $o->driver->phone] : null,
            'done' => $o->isCompleted() || $o->isCancelled()];
    }

    public static function trackUrl(CashierCourierJob $job): string
    {
        return rtrim((string) config('app.url'), '/').'/d/'.$job->public_token;
    }

    public static function label(Order $o): string
    {
        return match ($o->status) {
            Order::STATUS_PREPARING => 'يتجهز في المحل',
            Order::STATUS_READY => 'ننتظر مندوب يقبل',
            Order::STATUS_ASSIGNED => 'المندوب في الطريق للمحل',
            Order::STATUS_PICKED_UP => 'استلمه المندوب',
            Order::STATUS_DELIVERING => 'في الطريق للعميل',
            Order::STATUS_DELIVERED, Order::STATUS_COMPLETED => 'وصل',
            default => 'ملغي',
        };
    }

    public static function straightKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;

        return round(6371.0088 * 2 * atan2(sqrt($a), sqrt(1 - $a)), 2);
    }

    private function number(): string
    {
        do {
            $number = 'ZADSYNC-C'.now()->format('ymd').'-'.Str::upper(Str::random(6));
        } while (Order::withTrashed()->where('number', $number)->exists());

        return $number;
    }
}
