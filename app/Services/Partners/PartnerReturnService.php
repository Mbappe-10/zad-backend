<?php

namespace App\Services\Partners;

use App\Models\PartnerAccount;
use App\Models\PartnerFamilyProduct;
use App\Models\PartnerReturn;
use App\Models\PartnerReturnItem;
use App\Models\PartnerSale;
use App\Models\PartnerSaleItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Returns on agency invoices. A return is its own document (credit note CN-…) linked to the invoice; the invoice
 * is never edited or deleted. Amounts are reversed from the values frozen on the invoice line (price, partner's
 * rate, partner's share, family's due), in halalas, so several partial returns always add up to the line exactly.
 * Stock comes back only for goods marked resellable. A return on a line already paid to the family stays open
 * and is deducted from that family's next statement.
 */
class PartnerReturnService
{
    public const CONDITIONS = ['resellable', 'damaged', 'expired'];

    public function __construct(
        private readonly PartnerTradeService $trade,
        private readonly PartnerFinanceAuditor $audit,
    ) {}

    /**
     * @param array<int, array{sale_item_id:int, qty:int, condition:string}> $lines
     * @param array{id:?int, name:?string, type:string} $actor
     */
    public function create(PartnerAccount $partner, int $saleId, array $lines, string $reason, string $refundMethod,
        ?string $idempotencyKey, array $actor, ?string $ip = null): PartnerReturn
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => ['اكتب سبب المرتجع.']]);
        }

        return DB::transaction(function () use ($partner, $saleId, $lines, $reason, $refundMethod, $idempotencyKey, $actor, $ip): PartnerReturn {
            // Lock the invoice: two returns on the same invoice are counted one after the other.
            $sale = PartnerSale::query()->whereKey($saleId)->where('partner_account_id', $partner->id)->lockForUpdate()->firstOrFail();
            if ($idempotencyKey && ($same = PartnerReturn::query()->where('partner_sale_id', $sale->id)->where('idempotency_key', $idempotencyKey)->first())) {
                return $same; // the same submit again: no second credit note
            }
            $saleItems = PartnerSaleItem::query()->where('partner_sale_id', $sale->id)->get()->keyBy('id');
            $done = PartnerReturnItem::query()->whereIn('partner_sale_item_id', $saleItems->keys())
                ->groupBy('partner_sale_item_id')
                ->selectRaw('partner_sale_item_id as id, SUM(qty) as qty, SUM(line_total) as total, SUM(commission_amount) as commission, SUM(zad_commission) as zad')
                ->get()->keyBy('id');

            $order = $sale->order_id ? \App\Models\Order::query()->find($sale->order_id) : null;
            $zadOn = $sale->channel === 'online' && $order !== null
                && ! in_array($order->status, [\App\Models\Order::STATUS_CANCELLED, \App\Models\Order::STATUS_REJECTED], true)
                && $order->payment_status !== \App\Models\Order::PAYMENT_REFUNDED;
            $rows = [];
            foreach (collect($lines)->groupBy('sale_item_id') as $itemId => $group) {
                $item = $saleItems[(int) $itemId] ?? null;
                if ($item === null) {
                    throw ValidationException::withMessages(['items' => ['سطر غير موجود في هذه الفاتورة.']]);
                }
                $qty = (int) $group->sum('qty');
                $condition = (string) $group->first()['condition'];
                if (! in_array($condition, self::CONDITIONS, true)) {
                    throw ValidationException::withMessages(['items' => ['حالة المنتج غير صحيحة.']]);
                }
                $already = (int) ($done[$item->id]->qty ?? 0);
                $left = (int) $item->qty - $already;
                if ($qty < 1 || $qty > $left) {
                    throw ValidationException::withMessages(['items' => ["«{$item->name}»: المتبقي للإرجاع {$left} فقط."]]);
                }
                // Halalas. The last unit returned takes whatever is left, so the line always balances to zero.
                $lineH = self::h($item->line_total);
                $commH = self::h($item->commission_amount);
                $doneLineH = self::h($done[$item->id]->total ?? 0);
                $doneCommH = self::h($done[$item->id]->commission ?? 0);
                $last = $qty === $left;
                $totalH = $last ? $lineH - $doneLineH : intdiv($lineH * $qty * 2 + (int) $item->qty, 2 * (int) $item->qty);
                $shareH = $last ? $commH - $doneCommH : intdiv($commH * $qty * 2 + (int) $item->qty, 2 * (int) $item->qty);
                // ZAD Sync's commission on an online sale is reversed on the returned part, from the frozen
                // values. A cancelled order is reversed by the order's own settlement, so never twice here.
                $zadLineH = $zadOn ? self::h($item->zad_commission ?? 0) : 0;
                $doneZadH = self::h($done[$item->id]->zad ?? 0);
                $zadH = $zadLineH === 0 ? 0 : ($last ? $zadLineH - $doneZadH : intdiv($zadLineH * $qty * 2 + (int) $item->qty, 2 * (int) $item->qty));
                $rows[] = compact('item', 'qty', 'condition', 'totalH', 'shareH', 'zadH');
            }
            if ($rows === []) {
                throw ValidationException::withMessages(['items' => ['اختر منتجاً واحداً على الأقل.']]);
            }

            PartnerAccount::query()->whereKey($partner->id)->lockForUpdate()->first();
            $seq = (int) PartnerReturn::query()->where('partner_account_id', $partner->id)->max('sequence') + 1;
            $totalH = array_sum(array_column($rows, 'totalH'));
            // VAT inside the price, only when the invoice carried VAT; the full return takes the remainder.
            $vatH = 0;
            if ((float) $sale->vat > 0) {
                $saleVatH = self::h($sale->vat);
                $doneVatH = self::h(PartnerReturn::query()->where('partner_sale_id', $sale->id)->sum('vat'));
                $allBack = $saleItems->every(fn ($i) => (int) ($done[$i->id]->qty ?? 0) + (int) (collect($rows)->firstWhere('item.id', $i->id)['qty'] ?? 0) >= (int) $i->qty);
                $vatH = $allBack ? $saleVatH - $doneVatH : intdiv($saleVatH * $totalH * 2 + self::h($sale->total), 2 * self::h($sale->total));
            }

            $return = PartnerReturn::query()->create([
                'partner_account_id' => $partner->id, 'partner_family_id' => $sale->partner_family_id, 'partner_sale_id' => $sale->id,
                'sequence' => $seq, 'number' => sprintf('CN-%d-%06d', $partner->id, $seq), 'idempotency_key' => $idempotencyKey,
                'reason' => mb_substr(trim($reason), 0, 300), 'refund_method' => $refundMethod,
                'subtotal' => ($totalH - $vatH) / 100, 'vat' => $vatH / 100, 'total' => $totalH / 100,
                'seller' => $sale->seller, 'agent' => $sale->agent, 'contract_number' => $sale->contract_number,
                'created_by' => $actor['id'] ?? null, 'created_by_name' => $actor['name'] ?? null,
                'approved_by_name' => $actor['name'] ?? null,
            ]);
            foreach ($rows as $r) {
                $item = $r['item'];
                $restock = $r['condition'] === 'resellable' ? $r['qty'] : 0;
                PartnerReturnItem::query()->create([
                    'partner_return_id' => $return->id, 'partner_sale_item_id' => $item->id,
                    'partner_family_product_id' => $item->partner_family_product_id, 'name' => $item->name,
                    'qty' => $r['qty'], 'unit_price' => $item->unit_price, 'line_total' => $r['totalH'] / 100,
                    'commission_rate' => $item->commission_rate, 'commission_amount' => $r['shareH'] / 100,
                    'family_amount' => ($r['totalH'] - $r['shareH']) / 100, 'zad_commission' => $r['zadH'] / 100,
                    'condition' => $r['condition'], 'restocked_qty' => $restock,
                ]);
                // Food that is damaged or expired never goes back on sale.
                if ($restock > 0 && $item->partner_family_product_id) {
                    PartnerFamilyProduct::query()->whereKey($item->partner_family_product_id)->first()?->increment('stock', $restock);
                }
            }
            $seller = (array) $sale->seller;
            if (! empty($seller['vat_number'])) {
                $return->update(['qr' => $this->trade->zatcaQr((string) $seller['store_name'], (string) $seller['vat_number'],
                    $return->created_at, $totalH / 100, $vatH / 100)]);
            }

            $this->audit->log($partner->id, 'return.created', $actor, 'partner_return', $return->id, null, [
                'invoice' => $sale->invoice_number, 'number' => $return->number, 'total' => $totalH / 100,
                'lines' => array_map(fn ($r) => ['item' => $r['item']->id, 'qty' => $r['qty'], 'condition' => $r['condition']], $rows),
            ], $reason, $ip);
            app(PartnerFamilyNotifier::class)->send($sale->partner_family_id, 'return', 'مرتجع على الفاتورة '.$sale->invoice_number,
                'بقيمة '.number_format($totalH / 100, 2).' ر.س. ينخصم نصيبك منه من مستحقاتك.');

            return $return->fresh('items');
        });
    }

    public function payload(PartnerReturn $r): array
    {
        $r->loadMissing('items');

        return [
            'id' => $r->id, 'number' => $r->number, 'invoice_id' => $r->partner_sale_id,
            'invoice_number' => PartnerSale::query()->whereKey($r->partner_sale_id)->value('invoice_number'),
            'family_id' => $r->partner_family_id, 'reason' => $r->reason, 'refund_method' => $r->refund_method,
            'subtotal' => (float) $r->subtotal, 'vat' => (float) $r->vat, 'total' => (float) $r->total,
            'seller' => $r->seller, 'agent' => $r->agent, 'contract_number' => $r->contract_number, 'qr' => $r->qr,
            'created_by' => $r->created_by_name, 'approved_by' => $r->approved_by_name,
            'created_at' => $r->created_at?->toIso8601String(),
            'items' => $r->items->map(fn ($i) => [
                'sale_item_id' => $i->partner_sale_item_id, 'name' => $i->name, 'qty' => (int) $i->qty,
                'unit_price' => (float) $i->unit_price, 'line_total' => (float) $i->line_total,
                'commission_amount' => (float) $i->commission_amount, 'family_amount' => (float) $i->family_amount,
                'condition' => $i->condition, 'restocked_qty' => (int) $i->restocked_qty,
                'settled' => $i->partner_settlement_id !== null,
            ])->values(),
        ];
    }

    /** What is still returnable on each line of an invoice. */
    public function returnable(PartnerSale $sale): array
    {
        $done = PartnerReturnItem::query()->whereIn('partner_sale_item_id', PartnerSaleItem::query()->where('partner_sale_id', $sale->id)->pluck('id'))
            ->groupBy('partner_sale_item_id')->selectRaw('partner_sale_item_id as id, SUM(qty) as qty')->pluck('qty', 'id');

        return PartnerSaleItem::query()->where('partner_sale_id', $sale->id)->get()->map(fn ($i) => [
            'sale_item_id' => $i->id, 'name' => $i->name, 'sold' => (int) $i->qty, 'returned' => (int) ($done[$i->id] ?? 0),
            'returnable' => (int) $i->qty - (int) ($done[$i->id] ?? 0), 'unit_price' => (float) $i->unit_price,
        ])->values()->all();
    }

    private static function h(mixed $sar): int
    {
        return (int) round(((float) $sar) * 100);
    }
}
