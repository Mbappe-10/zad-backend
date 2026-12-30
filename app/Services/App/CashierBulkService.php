<?php

namespace App\Services\App;

use App\Models\CashierBulkOrder;
use App\Models\CashierBulkPayment;
use App\Models\Product;
use App\Models\SaleReceipt;
use App\Models\Store;
use App\Services\SaleReceiptService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «طلبات الكميات» at the cashier: an occasion or a café orders for a later day, pays a deposit now and
 * the rest later. It becomes a sale, with its invoice, only on delivery and only when fully paid.
 */
class CashierBulkService
{
    /** The payment method on the invoice: the money came in earlier, in parts. */
    public const METHOD = 'prepaid';

    public const PAY_METHODS = CashierCreditService::PAY_METHODS;

    public const TZ = 'Asia/Riyadh';

    private static ?bool $ready = null;

    public function __construct(
        private readonly CashierZadService $cashier,
        private readonly FeatureRollout $rollout,
        private readonly SaleReceiptService $receipts,
    ) {}

    public function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('cashier_bulk_payments');
    }

    public function open(Store $store): bool
    {
        return $this->ready() && $this->rollout->on('bulk_orders', $store)
            && (bool) ($this->cashier->entitlement($store->productiveFamily)['features']['bulk_orders'] ?? false);
    }

    /** Orders already taken can be finished after the feature is closed. */
    public function usable(Store $store): bool
    {
        return $this->ready() && ($this->open($store) || CashierBulkOrder::query()->where('store_id', $store->id)->exists());
    }

    /** The wholesale button on the store page: needs a pickup place to price the delivery. */
    public function online(Store $store): bool
    {
        return $store->status === 'active' && $store->pickup_latitude !== null && $store->pickup_longitude !== null && $this->open($store);
    }

    /** @param array{customer_name: string, customer_phone: string, items: list<array>, deliver_at: string, note?: ?string, vat?: bool} $data */
    public function create(Store $store, array $data, array $actor): CashierBulkOrder
    {
        $phone = CashierGrowthService::normalizePhone($data['customer_phone']);
        abort_if($phone === null, 422, 'اكتب جوال العميل صحيح، مثل 05XXXXXXXX.');
        $ids = collect($data['items'])->pluck('product_id')->filter()->unique();
        $products = Product::query()->where('store_id', $store->id)->whereIn('id', $ids)->get()->keyBy('id');
        abort_unless($products->count() === $ids->count(), 422, 'منتج غير موجود في متجرك.');
        $items = array_map(fn (array $i): array => [
            'product_id' => $i['product_id'] ?? null,
            'name' => isset($i['product_id']) ? (string) $products[$i['product_id']]->name_ar : trim((string) $i['name']),
            'quantity' => (int) $i['quantity'],
            'unit_price' => round((float) $i['unit_price'], 2),
        ], $data['items']);
        $net = round(array_sum(array_map(fn (array $i): float => $i['quantity'] * $i['unit_price'], $items)), 2);
        abort_if($net <= 0, 422, 'اكتب الأسعار أول.');
        $linked = app(ZatcaService::class)->activeUnit($store) !== null;
        $vat = $linked || ! empty($data['vat']);
        abort_if($vat && ! $store->vat_number, 422, 'أضف الرقم الضريبي في بيانات المتجر أول.');

        $order = CashierBulkOrder::query()->create([
            'store_id' => $store->id, 'customer_name' => trim($data['customer_name']), 'customer_phone' => $phone, 'items' => $items,
            'vat' => $vat, 'total' => round($net + ($vat ? app(StoreTaxService::class)->vatFor($net) : 0), 2),
            'deliver_at' => Carbon::parse($data['deliver_at'])->utc(), 'note' => $data['note'] ?? null,
        ] + array_intersect_key($actor, array_flip(['staff_id', 'staff_name'])));
        $order->update(['number' => 'ZS-B-'.str_pad((string) $order->id, 6, '0', STR_PAD_LEFT)]);

        return $order;
    }

    public function pay(CashierBulkOrder $order, float $amount, string $method, array $actor): CashierBulkPayment
    {
        return DB::transaction(function () use ($order, $amount, $method, $actor): CashierBulkPayment {
            $locked = $this->lockOpen($order);
            abort_if(CashierBulkPayment::query()->where('bulk_order_id', $locked->id)->where('method', $method)->where('amount', round($amount, 2))
                ->where('created_at', '>=', now()->subSeconds(10))->exists(), 409, 'هذي الدفعة مسجلة قبل لحظات.');
            $left = $this->left($locked);
            abort_if($left <= 0, 422, 'الطلب مدفوع كامل.');
            abort_if(round($amount, 2) > $left, 422, 'المبلغ أكثر من الباقي ('.CashierCreditService::money($left).' ر.س).');

            return $this->write($locked, $amount, $method, $actor);
        });
    }

    /** Handed over: the rest is collected (when any) and the sale gets its invoice. */
    public function deliver(Store $store, CashierBulkOrder $order, ?string $method, array $actor): SaleReceipt
    {
        $order = DB::transaction(function () use ($order, $method, $actor): CashierBulkOrder {
            $locked = $this->lockOpen($order);
            $left = $this->left($locked);
            if ($left > 0) {
                abort_if($method === null, 422, 'باقي '.CashierCreditService::money($left).' ر.س. اختر كيف استلمتها.');
                $this->write($locked, $left, $method, $actor);
            }

            return $locked;
        });

        return $this->receipts->issueQuickSale($store, $order->items, self::METHOD, 'shop', '0'.substr($order->customer_phone, 3), 0, [
            'cashier_staff_id' => $actor['staff_id'] ?? null, 'cashier_shift_id' => $actor['shift_id'] ?? null, 'staff_name' => $actor['staff_name'] ?? null,
        ], ['vat' => $order->vat, 'customer_name' => $order->customer_name], function (SaleReceipt $receipt) use ($order): void {
            $locked = $this->lockOpen($order);
            abort_if(abs((float) $receipt->total - (float) $locked->total) > 0.01, 422, 'إعدادات الضريبة تغيّرت بعد الطلب. ألغِ الطلب وسجّله من جديد.');
            $locked->update(['status' => 'delivered', 'sale_receipt_id' => $receipt->id]);
        });
    }

    /** Whatever was paid goes back the way the shop chooses; the shop may keep part of the deposit by agreement. */
    public function cancel(CashierBulkOrder $order, string $reason, float $refund, string $method, array $actor): CashierBulkOrder
    {
        return DB::transaction(function () use ($order, $reason, $refund, $method, $actor): CashierBulkOrder {
            $locked = $this->lockOpen($order);
            $paid = $this->paid($locked);
            abort_if(round($refund, 2) > $paid, 422, 'المدفوع '.CashierCreditService::money($paid).' ر.س بس.');
            if ($refund > 0) {
                $this->write($locked, -$refund, $method, $actor);
            }
            $locked->update(['status' => 'cancelled', 'cancel_reason' => $reason]);

            return $locked;
        });
    }

    public function list(Store $store, string $status): Collection
    {
        return CashierBulkOrder::query()->with('payments')->where('store_id', $store->id)
            ->when($status === 'open', fn ($q) => $q->where('status', 'open')->orderBy('deliver_at'), fn ($q) => $q->where('status', '!=', 'open')->latest('updated_at'))
            ->limit(200)->get()->map(fn (CashierBulkOrder $o): array => $this->payload($o));
    }

    public function payload(CashierBulkOrder $o): array
    {
        $o->loadMissing('payments');
        $paid = round((float) $o->payments->sum('amount'), 2);

        return ['id' => $o->id, 'number' => $o->number, 'customer_name' => $o->customer_name, 'customer_phone' => $o->customer_phone,
            'items' => $o->items, 'vat' => $o->vat, 'total' => (float) $o->total, 'paid' => $paid,
            'left' => $o->status === 'open' ? max(0, round((float) $o->total - $paid, 2)) : 0,
            'deliver_at' => $o->deliver_at?->toISOString(), 'note' => $o->note, 'status' => $o->status, 'cancel_reason' => $o->cancel_reason,
            'late' => $o->status === 'open' && (bool) $o->deliver_at?->isPast(), 'staff_name' => $o->staff_name,
            'receipt_url' => $o->sale_receipt_id ? (($r = SaleReceipt::query()->find($o->sale_receipt_id)) ? $this->receipts->publicUrl($r) : null) : null,
            'payments' => $o->payments->map(fn (CashierBulkPayment $p): array => ['id' => $p->id, 'amount' => (float) $p->amount,
                'method_label' => self::PAY_METHODS[$p->method] ?? $p->method, 'staff_name' => $p->staff_name, 'at' => $p->created_at?->toISOString()])->values()];
    }

    public function collected(Store $store, Carbon $from, Carbon $to): Collection
    {
        return $this->ready() ? $this->byMethod(CashierBulkPayment::query()->where('store_id', $store->id)->whereBetween('created_at', [$from, $to])) : collect();
    }

    public function collectedInShift(int $shiftId): Collection
    {
        return $this->ready() ? $this->byMethod(CashierBulkPayment::query()->where('shift_id', $shiftId)) : collect();
    }

    private function byMethod($query): Collection
    {
        return $query->get(['method', 'amount'])->groupBy('method')->map(fn (Collection $g, string $m): array => [
            'method' => $m, 'label' => self::PAY_METHODS[$m] ?? $m, 'count' => $g->count(), 'total' => round((float) $g->sum('amount'), 2)])->values();
    }

    private function lockOpen(CashierBulkOrder $order): CashierBulkOrder
    {
        $locked = CashierBulkOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
        abort_unless($locked->status === 'open', 422, $locked->status === 'delivered' ? 'الطلب مسلّم من قبل.' : 'الطلب ملغي.');

        return $locked;
    }

    private function paid(CashierBulkOrder $order): float
    {
        return round((float) CashierBulkPayment::query()->where('bulk_order_id', $order->id)->sum('amount'), 2);
    }

    private function left(CashierBulkOrder $order): float
    {
        return max(0, round((float) $order->total - $this->paid($order), 2));
    }

    private function write(CashierBulkOrder $order, float $amount, string $method, array $actor): CashierBulkPayment
    {
        return CashierBulkPayment::query()->create(['store_id' => $order->store_id, 'bulk_order_id' => $order->id,
            'amount' => round($amount, 2), 'method' => $method] + $actor);
    }
}
