<?php

namespace App\Services\Partners;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PartnerAccount;
use App\Models\PartnerFamily;
use App\Models\PartnerFamilyProduct;
use App\Models\PartnerOnlineReservation;
use App\Models\PartnerOrderTerm;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Online orders of a partner's families' products, hooked on the existing order flow (no payment file is
 * touched):
 *  - an order line for a published family product RESERVES its units inside the order's own transaction
 *    (row lock on the family product, so the cashier and the store never sell the last piece twice);
 *    an unavailable, expired or unapproved product makes the order fail before any payment;
 *  - when the order is PAID, each family's reserved units become one agency invoice (channel «online»),
 *    with the price, the partner's share and ZAD Sync's rate frozen at order time;
 *  - a cancelled, rejected or failed order releases its units; after payment, a cancellation issues
 *    credit notes through the P1 returns.
 * Nothing here ever throws on the payment path: a problem after payment is marked «review» and logged.
 */
class PartnerOnlineOrderService
{
    public function __construct(
        private readonly PartnerStockService $stock,
        private readonly PartnerTradeService $trade,
        private readonly PartnerOnlineCatalogService $catalog,
    ) {}

    /** Called for every new order line. Ordinary products and direct families: nothing happens. */
    public function reserve(OrderItem $item): void
    {
        $fpId = Product::query()->withTrashed()->whereKey($item->product_id)->value('partner_family_product_id');
        if (! $fpId) {
            return;
        }
        $p = PartnerFamilyProduct::query()->whereKey($fpId)->lockForUpdate()->first();
        $refuse = fn (string $why) => throw ValidationException::withMessages(['items' => ["«{$item->product_name}»: {$why}"]]);
        if ($p === null || $p->online_status !== 'published') {
            $refuse('غير متاح للطلب الحين.');
        }
        $family = PartnerFamily::query()->find($p->partner_family_id);
        $contract = $family ? $this->trade->contractFor($family) : null;
        if (! $p->is_active || $family?->status !== 'active' || $contract === null) {
            $refuse('غير متاح للطلب الحين.');
        }
        $sellable = $this->stock->sellable($p);
        if ((int) $item->quantity > $sellable) {
            $refuse($sellable > 0 ? "باقي {$sellable} فقط." : 'نفذت الكمية.');
        }
        $partner = PartnerAccount::query()->findOrFail($p->partner_account_id);
        $terms = PartnerOrderTerm::query()->where('order_id', $item->order_id)->first();
        PartnerOnlineReservation::query()->create([
            'order_id' => $item->order_id, 'order_item_id' => $item->id, 'partner_account_id' => $partner->id,
            'partner_family_id' => $family->id, 'partner_family_product_id' => $p->id, 'qty' => (int) $item->quantity,
            'unit_price' => $item->unit_price,
            'commission_rate' => $p->commission_rate !== null ? (float) $p->commission_rate : (float) ($partner->families_commission_rate ?? 20),
            'zad_rate' => (float) ($terms?->zad_rate ?? 0),
            'contract_number' => $contract->contract_number, 'vat_number' => $family->tax_status === 'registered' ? $family->vat_number : null,
            'status' => 'reserved',
        ]);
        $p->increment('reserved', (int) $item->quantity);
        $this->catalog->sync($p->fresh());
    }

    /** The order changed: paid → invoices; cancelled / rejected / failed → release or credit notes. */
    public function orderChanged(Order $order): void
    {
        try {
            if ($order->wasChanged('payment_status') && $order->payment_status === Order::PAYMENT_PAID) {
                $this->consume($order);
            }
            $ended = in_array($order->status, [Order::STATUS_CANCELLED, Order::STATUS_REJECTED], true)
                || in_array($order->payment_status, [Order::PAYMENT_FAILED, Order::PAYMENT_REFUNDED], true);
            if ($ended && ($order->wasChanged('status') || $order->wasChanged('payment_status'))) {
                $this->release($order, 'order ended: '.$order->status.'/'.$order->payment_status);
                $this->creditAfterPayment($order);
            }
        } catch (\Throwable $e) {
            report($e);
            PartnerOnlineReservation::query()->where('order_id', $order->id)->whereIn('status', ['reserved'])
                ->update(['status' => 'review', 'note' => mb_substr($e->getMessage(), 0, 300)]);
        }
    }

    /** Payment succeeded: units leave the shelf, and each family gets its agency invoice. */
    public function consume(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            // Paid after its hold expired: take the units again if they are still there, otherwise flag it.
            foreach (PartnerOnlineReservation::query()->where('order_id', $order->id)->where('status', 'released')
                ->where('note', 'like', 'hold expired%')->lockForUpdate()->get() as $late) {
                $p = PartnerFamilyProduct::query()->whereKey($late->partner_family_product_id)->lockForUpdate()->first();
                if ($p && $this->stock->sellable($p) >= (int) $late->qty) {
                    $p->increment('reserved', (int) $late->qty);
                    $late->update(['status' => 'reserved', 'note' => 're-reserved on late payment']);
                } else {
                    $late->update(['status' => 'review', 'note' => 'paid after hold expired; units no longer available']);
                }
            }
            $rows = PartnerOnlineReservation::query()->where('order_id', $order->id)->where('status', 'reserved')->lockForUpdate()->get();
            foreach ($rows->groupBy('partner_family_id') as $familyId => $group) {
                $partner = PartnerAccount::query()->whereKey($group->first()->partner_account_id)->lockForUpdate()->firstOrFail();
                $family = PartnerFamily::query()->findOrFail($familyId);
                $products = PartnerFamilyProduct::query()->whereIn('id', $group->pluck('partner_family_product_id'))->lockForUpdate()->get()->keyBy('id');
                $lines = $group->map(fn ($r) => ['product' => $products[$r->partner_family_product_id], 'qty' => (int) $r->qty,
                    'unit_price' => (float) $r->unit_price, 'rate' => (float) $r->commission_rate, 'zad_rate' => (float) $r->zad_rate])->all();
                $sale = $this->trade->issue($partner, $family, $group->first()->contract_number, $group->first()->vat_number, $lines, [
                    'payment_method' => 'online', 'cashier_name' => null, 'channel' => 'online', 'order_id' => $order->id,
                    'payment_reference' => $order->payment_reference ?? $order->number,
                ], true);
                foreach ($group as $r) {
                    $products[$r->partner_family_product_id]->decrement('reserved', (int) $r->qty);
                    $r->update(['status' => 'consumed', 'partner_sale_id' => $sale->id]);
                }
                app(PartnerFamilyNotifier::class)->send($family, 'sale', 'طلب أونلاين: '.$sale->items->map(fn ($i) => "{$i->qty} × {$i->name}")->implode('، '),
                    'بقيمة '.number_format((float) $sale->total, 2).' ر.س • فاتورة '.$sale->invoice_number);
            }
        });
        foreach (PartnerOnlineReservation::query()->where('order_id', $order->id)->pluck('partner_family_product_id')->unique() as $id) {
            $this->catalog->sync(PartnerFamilyProduct::query()->findOrFail($id));
        }
    }

    /** Unpaid units go back on sale. Idempotent. */
    public function release(Order $order, string $why): void
    {
        DB::transaction(function () use ($order, $why): void {
            foreach (PartnerOnlineReservation::query()->where('order_id', $order->id)->where('status', 'reserved')->lockForUpdate()->get() as $r) {
                PartnerFamilyProduct::query()->whereKey($r->partner_family_product_id)->lockForUpdate()->first()?->decrement('reserved', (int) $r->qty);
                $r->update(['status' => 'released', 'note' => mb_substr($why, 0, 300)]);
            }
        });
        foreach (PartnerOnlineReservation::query()->where('order_id', $order->id)->pluck('partner_family_product_id')->unique() as $id) {
            $this->catalog->sync(PartnerFamilyProduct::query()->findOrFail($id));
        }
    }

    /**
     * A paid order cancelled before pickup: its units never left the partner, so they come back on sale.
     * After pickup, the return is left to the partner (it decides the condition of food that left).
     * The customer's refund itself goes through the existing payment system; this only issues the credit notes.
     */
    private function creditAfterPayment(Order $order): void
    {
        // Status just before the cancellation: only before pickup did the goods never leave the partner.
        $before = (string) $order->getOriginal('status');
        if (! in_array($before, [Order::STATUS_PENDING, Order::STATUS_ACCEPTED, Order::STATUS_PREPARING, Order::STATUS_READY, Order::STATUS_ASSIGNED], true)) {
            return;
        }
        $returns = app(PartnerReturnService::class);
        foreach (\App\Models\PartnerSale::query()->with('items')->where('order_id', $order->id)->get() as $sale) {
            $left = collect($returns->returnable($sale))->where('returnable', '>', 0);
            if ($left->isEmpty()) {
                continue;
            }
            $returns->create(PartnerAccount::query()->findOrFail($sale->partner_account_id), $sale->id,
                $left->map(fn ($l) => ['sale_item_id' => $l['sale_item_id'], 'qty' => $l['returnable'], 'condition' => 'resellable'])->values()->all(),
                'إلغاء الطلب '.$order->number.' قبل استلامه', 'online', 'order-cancel-'.$order->id,
                ['type' => 'system', 'id' => null, 'name' => 'إلغاء طلب أونلاين']);
        }
    }

    /**
     * Safety net: units held by orders left unpaid longer than the hold time (owner setting, 15 minutes by
     * default) go back on sale. An order whose payment is still in progress keeps its hold for up to the
     * gateway window; a payment confirmed later re-takes the units if they are still there (see consume()).
     */
    public function releaseStale(?int $minutes = null): int
    {
        $minutes ??= max(5, (int) app(PartnerSettings::class)->number('reservationHoldMinutes'));
        $orders = PartnerOnlineReservation::query()->where('status', 'reserved')->where('created_at', '<', now()->subMinutes($minutes))
            ->pluck('order_id')->unique();
        $n = 0;
        foreach (Order::query()->whereIn('id', $orders)->where('payment_status', '!=', Order::PAYMENT_PAID)->get() as $order) {
            if ($this->paymentInProgress($order)) {
                continue;
            }
            $this->release($order, 'hold expired after '.$minutes.' minutes unpaid');
            $n++;
        }

        return $n;
    }

    /** A gateway attempt started in the last 30 minutes and not failed yet: the customer may be paying now. */
    private function paymentInProgress(Order $order): bool
    {
        return \Illuminate\Support\Facades\Schema::hasTable('zad_payment_attempts') && DB::table('zad_payment_attempts')
            ->where('order_id', $order->id)->whereNotIn('status', ['failed', 'cancelled', 'canceled', 'expired'])
            ->where('updated_at', '>=', now()->subMinutes(30))->exists();
    }
}
