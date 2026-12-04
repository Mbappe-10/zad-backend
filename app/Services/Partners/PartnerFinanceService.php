<?php

namespace App\Services\Partners;

use App\Models\PartnerAccount;
use App\Models\PartnerFamily;
use App\Models\PartnerFamilyProduct;
use App\Models\PartnerSale;
use App\Models\PartnerSaleItem;
use App\Models\PartnerSettlement;
use App\Models\PartnerSupplyItem;
use App\Models\PartnerSupplyRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The partner's money in one place: what each product sold, its share, what each family is owed,
 * paying families (a settlement freezes the lines it pays so they are never paid twice),
 * product economics, and the stock report.
 */
class PartnerFinanceService
{
    /** Sold lines of this partner in [from, to], for the given families, optionally only unpaid ones. */
    private function lines(PartnerAccount $partner, ?Carbon $from, ?Carbon $to, array $familyIds, bool $unpaidOnly): Builder
    {
        return PartnerSaleItem::query()
            ->join('partner_sales', 'partner_sales.id', '=', 'partner_sale_items.partner_sale_id')
            ->where('partner_sales.partner_account_id', $partner->id)
            ->when($from, fn ($q) => $q->where('partner_sales.created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('partner_sales.created_at', '<=', $to))
            ->when($familyIds, fn ($q) => $q->whereIn('partner_sales.partner_family_id', $familyIds))
            ->when($unpaidOnly, fn ($q) => $q->whereNull('partner_sale_items.partner_settlement_id'));
    }

    /** Per product (and its family): quantity, sales, the partner's share and the family's due. */
    public function summary(PartnerAccount $partner, ?Carbon $from, ?Carbon $to, array $familyIds, bool $unpaidOnly): array
    {
        $rows = $this->lines($partner, $from, $to, $familyIds, $unpaidOnly)
            ->groupBy('partner_sales.partner_family_id', 'partner_sale_items.partner_family_product_id', 'partner_sale_items.name')
            ->selectRaw('partner_sales.partner_family_id as family_id, partner_sale_items.partner_family_product_id as product_id,
                partner_sale_items.name as name, SUM(partner_sale_items.qty) as qty, SUM(partner_sale_items.line_total) as sales,
                SUM(partner_sale_items.commission_amount) as commission, SUM(partner_sale_items.family_amount) as due,
                MIN(partner_sale_items.commission_rate) as rate_min, MAX(partner_sale_items.commission_rate) as rate_max')
            ->get();
        $names = PartnerFamily::query()->whereIn('id', $rows->pluck('family_id')->unique())->pluck('store_name', 'id');
        $products = $rows->map(fn ($r) => [
            'family_id' => (int) $r->family_id, 'family' => $names[$r->family_id] ?? '—',
            'product_id' => $r->product_id ? (int) $r->product_id : null, 'name' => $r->name,
            'qty' => (int) $r->qty, 'sales' => round((float) $r->sales, 2),
            'rate' => (float) $r->rate_min === (float) $r->rate_max ? (float) $r->rate_min : null,
            'commission' => round((float) $r->commission, 2), 'due' => round((float) $r->due, 2),
        ])->sortBy([['family', 'asc'], ['name', 'asc']])->values();
        $families = $products->groupBy('family_id')->map(fn (Collection $g, $id) => [
            'family_id' => (int) $id, 'family' => $g->first()['family'],
            'qty' => $g->sum('qty'), 'sales' => round($g->sum('sales'), 2),
            'commission' => round($g->sum('commission'), 2), 'due' => round($g->sum('due'), 2),
        ])->values();

        return [
            'products' => $products,
            'families' => $families,
            'totals' => [
                'qty' => $products->sum('qty'), 'sales' => round($products->sum('sales'), 2),
                'commission' => round($products->sum('commission'), 2), 'due' => round($products->sum('due'), 2),
            ],
        ];
    }

    /** Every sold line, for the monthly PDF: date and time, invoice, family, product, cashier, share, due. */
    public function detail(PartnerAccount $partner, ?Carbon $from, ?Carbon $to, array $familyIds): Collection
    {
        $rows = $this->lines($partner, $from, $to, $familyIds, false)
            ->orderBy('partner_sales.created_at')
            ->get([
                'partner_sales.created_at as at', 'partner_sales.invoice_number', 'partner_sales.partner_family_id as family_id',
                'partner_sales.cashier_name', 'partner_sale_items.name', 'partner_sale_items.qty', 'partner_sale_items.unit_price',
                'partner_sale_items.line_total', 'partner_sale_items.commission_rate', 'partner_sale_items.commission_amount',
                'partner_sale_items.family_amount', 'partner_sale_items.partner_settlement_id',
            ]);
        $names = PartnerFamily::query()->whereIn('id', $rows->pluck('family_id')->unique())->pluck('store_name', 'id');

        return $rows->map(fn ($r) => [
            'at' => Carbon::parse($r->at)->toIso8601String(), 'invoice_number' => $r->invoice_number,
            'family' => $names[$r->family_id] ?? '—', 'cashier' => $r->cashier_name, 'product' => $r->name,
            'qty' => (int) $r->qty, 'unit_price' => (float) $r->unit_price, 'total' => (float) $r->line_total,
            'rate' => (float) $r->commission_rate, 'commission' => (float) $r->commission_amount,
            'due' => (float) $r->family_amount, 'settled' => $r->partner_settlement_id !== null,
        ]);
    }

    /** Pays the chosen families everything unpaid in the period. Lines get the settlement, so never twice. */
    public function settle(PartnerAccount $partner, ?Carbon $from, ?Carbon $to, array $familyIds, ?string $note, int $actorId): PartnerSettlement
    {
        abort_if($familyIds === [], 422, 'اختر أسرة واحدة على الأقل.');
        $own = PartnerFamily::query()->where('partner_account_id', $partner->id)->whereIn('id', $familyIds)->pluck('id')->all();
        abort_if(count($own) !== count(array_unique($familyIds)), 404, 'أسرة غير موجودة.');

        return DB::transaction(function () use ($partner, $from, $to, $own, $note, $actorId): PartnerSettlement {
            PartnerAccount::query()->whereKey($partner->id)->lockForUpdate()->first();
            $summary = $this->summary($partner, $from, $to, $own, true);
            abort_if($summary['totals']['qty'] === 0, 409, 'ما فيه مبيعات غير مسوّاة لهذي الأسر في الفترة.');
            $count = PartnerSettlement::query()->where('partner_account_id', $partner->id)->count();
            $settlement = PartnerSettlement::query()->create([
                'partner_account_id' => $partner->id,
                'number' => sprintf('STL-%d-%04d', $partner->id, $count + 1),
                'period_from' => $from?->toDateString(),
                'period_to' => $to?->toDateString(),
                'families' => $summary['families']->all(),
                'sales_total' => $summary['totals']['sales'],
                'commission_total' => $summary['totals']['commission'],
                'family_total' => $summary['totals']['due'],
                'items_count' => $summary['totals']['qty'],
                'note' => $note ? trim($note) : null,
                'created_by' => $actorId,
            ]);
            $ids = $this->lines($partner, $from, $to, $own, true)->pluck('partner_sale_items.id');
            PartnerSaleItem::query()->whereIn('id', $ids)->update(['partner_settlement_id' => $settlement->id]);
            \App\Models\PartnerSettlementRequest::query()->where('partner_account_id', $partner->id)->whereIn('partner_family_id', $own)
                ->where('status', 'pending')->update(['status' => 'settled', 'partner_settlement_id' => $settlement->id]);
            foreach ($summary['families'] as $f) {
                app(PartnerFamilyNotifier::class)->send($f['family_id'], 'settlement', 'وصلتك مستحقاتك: '.number_format($f['due'], 2).' ر.س',
                    "تسوية {$settlement->number} عن {$f['qty']} قطعة. افتحي «مستحقاتي» ووقّعي إقرار الاستلام.");
            }

            return $settlement;
        });
    }

    public function settlementPayload(PartnerSettlement $s): array
    {
        return [
            'id' => $s->id, 'number' => $s->number, 'from' => $s->period_from?->toDateString(), 'to' => $s->period_to?->toDateString(),
            'families' => $s->families, 'sales' => (float) $s->sales_total, 'commission' => (float) $s->commission_total,
            'due' => (float) $s->family_total, 'qty' => (int) $s->items_count, 'note' => $s->note,
            'created_at' => $s->created_at?->toIso8601String(),
            // Which families signed their receipt of this payment.
            'acks' => \App\Models\PartnerSettlementAck::query()->where('partner_settlement_id', $s->id)->get()
                ->map(fn ($a) => ['family_id' => $a->partner_family_id, 'signed_at' => $a->signed_at?->toIso8601String()])->values(),
        ];
    }

    /** «المنتج والتكلفة»: per product, the price, the partner's share per unit, the family's, and the totals so far. */
    public function economics(PartnerAccount $partner): array
    {
        $default = (float) ($partner->families_commission_rate ?? 20);
        $sold = PartnerSaleItem::query()->join('partner_sales', 'partner_sales.id', '=', 'partner_sale_items.partner_sale_id')
            ->where('partner_sales.partner_account_id', $partner->id)
            ->groupBy('partner_sale_items.partner_family_product_id')
            ->selectRaw('partner_sale_items.partner_family_product_id as id, SUM(qty) as qty, SUM(commission_amount) as profit, SUM(line_total) as sales')
            ->get()->keyBy('id');
        $names = PartnerFamily::query()->where('partner_account_id', $partner->id)->pluck('store_name', 'id');

        return [
            'default_rate' => $default,
            'products' => PartnerFamilyProduct::query()->where('partner_account_id', $partner->id)->orderBy('name')->get()
                ->map(function (PartnerFamilyProduct $p) use ($default, $sold, $names) {
                    $rate = $p->commission_rate !== null ? (float) $p->commission_rate : $default;
                    $unit = round((float) $p->price * $rate / 100, 2);
                    $s = $sold[$p->id] ?? null;

                    return [
                        'id' => $p->id, 'name' => $p->name, 'family' => $names[$p->partner_family_id] ?? '—',
                        'family_id' => $p->partner_family_id, 'price' => (float) $p->price, 'rate' => $rate,
                        'custom_rate' => $p->commission_rate !== null, 'partner_per_unit' => $unit,
                        'family_per_unit' => round((float) $p->price - $unit, 2), 'stock' => (int) $p->stock,
                        'stock_profit' => round($unit * (int) $p->stock, 2),
                        'sold_qty' => (int) ($s->qty ?? 0), 'sold_profit' => round((float) ($s->profit ?? 0), 2),
                        'sold_sales' => round((float) ($s->sales ?? 0), 2), 'is_active' => (bool) $p->is_active,
                    ];
                })->values(),
        ];
    }

    /** Stock report: what came in (accepted), what was refused and why, what sold, and what is left. */
    public function stock(PartnerAccount $partner, ?Carbon $from, ?Carbon $to): array
    {
        $supply = PartnerSupplyItem::query()
            ->join('partner_supply_requests', 'partner_supply_requests.id', '=', 'partner_supply_items.partner_supply_request_id')
            ->where('partner_supply_requests.partner_account_id', $partner->id)
            ->whereIn('partner_supply_requests.status', ['received', 'rejected'])
            ->when($from, fn ($q) => $q->where('partner_supply_requests.received_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('partner_supply_requests.received_at', '<=', $to))
            ->get(['partner_supply_items.partner_family_product_id as id', 'qty_accepted', 'qty_rejected', 'partner_supply_items.reject_reason', 'partner_supply_requests.number']);
        $sold = $this->lines($partner, $from, $to, [], false)->groupBy('partner_sale_items.partner_family_product_id')
            ->selectRaw('partner_sale_items.partner_family_product_id as id, SUM(qty) as qty')->pluck('qty', 'id');
        $names = PartnerFamily::query()->where('partner_account_id', $partner->id)->pluck('store_name', 'id');

        return PartnerFamilyProduct::query()->where('partner_account_id', $partner->id)->orderBy('partner_family_id')->orderBy('name')->get()
            ->map(function (PartnerFamilyProduct $p) use ($supply, $sold, $names) {
                $mine = $supply->where('id', $p->id);

                return [
                    'family' => $names[$p->partner_family_id] ?? '—', 'product' => $p->name,
                    'received' => (int) $mine->sum('qty_accepted'), 'rejected' => (int) $mine->sum('qty_rejected'),
                    'reasons' => $mine->where('qty_rejected', '>', 0)->map(fn ($i) => "{$i->number}: {$i->qty_rejected} — {$i->reject_reason}")->values(),
                    'sold' => (int) ($sold[$p->id] ?? 0), 'stock' => (int) $p->stock,
                ];
            })->filter(fn ($r) => $r['received'] + $r['rejected'] + $r['sold'] + $r['stock'] > 0)->values()->all();
    }

    /** The family's own money: what is owed now, what was paid, and each payment. */
    public function familyDues(PartnerFamily $family): array
    {
        $base = PartnerSaleItem::query()->join('partner_sales', 'partner_sales.id', '=', 'partner_sale_items.partner_sale_id')
            ->where('partner_sales.partner_family_id', $family->id);
        $settlements = PartnerSettlement::query()->where('partner_account_id', $family->partner_account_id)->latest('id')->limit(200)->get()
            ->map(function (PartnerSettlement $s) use ($family) {
                $mine = collect($s->families)->firstWhere('family_id', $family->id);

                $ack = $mine ? \App\Models\PartnerSettlementAck::query()->where('partner_settlement_id', $s->id)
                    ->where('partner_family_id', $family->id)->first() : null;

                return $mine ? ['id' => $s->id, 'number' => $s->number, 'from' => $s->period_from?->toDateString(), 'to' => $s->period_to?->toDateString(),
                    'due' => (float) $mine['due'], 'sales' => (float) $mine['sales'], 'commission' => (float) $mine['commission'],
                    'qty' => (int) $mine['qty'], 'at' => $s->created_at?->toIso8601String(),
                    'acknowledged_at' => $ack?->signed_at?->toIso8601String()] : null;
            })->filter()->values();
        $pending = \App\Models\PartnerSettlementRequest::query()->where('partner_family_id', $family->id)->where('status', 'pending')->latest('id')->first();

        return [
            'unpaid' => round((float) (clone $base)->whereNull('partner_sale_items.partner_settlement_id')->sum('partner_sale_items.family_amount'), 2),
            'paid' => round((float) (clone $base)->whereNotNull('partner_sale_items.partner_settlement_id')->sum('partner_sale_items.family_amount'), 2),
            'settlements' => $settlements,
            'pending_request' => $pending ? ['amount' => (float) $pending->amount, 'at' => $pending->created_at?->toIso8601String()] : null,
        ];
    }

    /** «طلب تسوية»: the family asks to be paid what is due now. One open request at a time. */
    public function requestSettlement(PartnerFamily $family, ?string $note): \App\Models\PartnerSettlementRequest
    {
        $due = $this->familyDues($family);
        abort_if($due['pending_request'] !== null, 409, 'عندك طلب تسوية مفتوح، الشريك يراجعه.');
        abort_if($due['unpaid'] <= 0, 409, 'ما عندك مستحقات غير مسوّاة الحين.');

        return \App\Models\PartnerSettlementRequest::query()->create([
            'partner_account_id' => $family->partner_account_id, 'partner_family_id' => $family->id,
            'amount' => $due['unpaid'], 'note' => $note ? trim($note) : null, 'status' => 'pending',
        ]);
    }

    /** Open requests for the partner's finance page. */
    public function openRequests(PartnerAccount $partner): array
    {
        $rows = \App\Models\PartnerSettlementRequest::query()->where('partner_account_id', $partner->id)->where('status', 'pending')->latest('id')->get();
        $names = PartnerFamily::query()->whereIn('id', $rows->pluck('partner_family_id'))->pluck('store_name', 'id');

        return $rows->map(fn ($r) => [
            'id' => $r->id, 'family_id' => $r->partner_family_id, 'family' => $names[$r->partner_family_id] ?? '—',
            'amount' => (float) $r->amount, 'note' => $r->note, 'at' => $r->created_at?->toIso8601String(),
        ])->values()->all();
    }

    /** «إقرار الاستلام»: the family signs that it received its part of a settlement. */
    public function acknowledge(PartnerFamily $family, int $settlementId, string $signature, ?string $ip): \App\Models\PartnerSettlementAck
    {
        $s = PartnerSettlement::query()->whereKey($settlementId)->where('partner_account_id', $family->partner_account_id)->firstOrFail();
        $mine = collect($s->families)->firstWhere('family_id', $family->id);
        abort_unless($mine !== null, 404);
        if (! preg_match('#^data:image/png;base64,[A-Za-z0-9+/=]{100,}$#', $signature) || strlen($signature) > 400_000) {
            throw \Illuminate\Validation\ValidationException::withMessages(['signature' => ['التوقيع غير صالح. وقّعي مرة ثانية.']]);
        }

        return \App\Models\PartnerSettlementAck::query()->firstOrCreate(
            ['partner_settlement_id' => $s->id, 'partner_family_id' => $family->id],
            ['amount' => $mine['due'], 'signature' => $signature, 'signed_at' => now(), 'ip' => $ip],
        );
    }

    /** Family home: products running low, stock close to expiry, and what sells best. */
    public function insights(PartnerFamily $family): array
    {
        $products = PartnerFamilyProduct::query()->where('partner_family_id', $family->id)->where('is_active', true)->get();
        $supplied = PartnerSupplyItem::query()->whereIn('partner_family_product_id', $products->pluck('id'))
            ->where('qty_accepted', '>', 0)->pluck('partner_family_product_id')->unique();
        $low = $products->filter(fn ($p) => $supplied->contains($p->id) && $p->stock <= 2)
            ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'stock' => (int) $p->stock])->values();
        $expiring = PartnerSupplyItem::query()
            ->whereIn('partner_family_product_id', $products->where('stock', '>', 0)->pluck('id'))
            ->where('qty_accepted', '>', 0)->whereNotNull('expires_on')
            ->whereDate('expires_on', '<=', now('Asia/Riyadh')->addDays(3)->toDateString())
            ->whereDate('expires_on', '>=', now('Asia/Riyadh')->subDays(7)->toDateString())
            ->orderBy('expires_on')->get()
            ->map(fn ($i) => ['name' => $products->firstWhere('id', $i->partner_family_product_id)?->name, 'expires_on' => $i->expires_on?->toDateString(),
                'qty' => (int) $i->qty_accepted, 'expired' => $i->expires_on?->isPast() && ! $i->expires_on?->isToday()])->values();
        $best = PartnerSaleItem::query()->join('partner_sales', 'partner_sales.id', '=', 'partner_sale_items.partner_sale_id')
            ->where('partner_sales.partner_family_id', $family->id)
            ->where('partner_sales.created_at', '>=', now()->subDays(30))
            ->groupBy('partner_sale_items.name')
            ->selectRaw('partner_sale_items.name as name, SUM(qty) as qty, SUM(line_total) as sales')
            ->orderByDesc('qty')->limit(5)->get()
            ->map(fn ($r) => ['name' => $r->name, 'qty' => (int) $r->qty, 'sales' => round((float) $r->sales, 2)])->values();

        return ['low_stock' => $low, 'expiring' => $expiring, 'best_sellers' => $best];
    }
}
