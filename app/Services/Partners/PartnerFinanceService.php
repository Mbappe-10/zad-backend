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
    /**
     * The money ledger of this partner in [from, to]: every invoice line (positive) and every credit-note line
     * (negative), with the values frozen when they were issued. Every report, due and settlement reads it,
     * so a return lowers sales, the partner's share and the family's due exactly as the invoice raised them.
     */
    public function ledger(PartnerAccount $partner, ?Carbon $from, ?Carbon $to, array $familyIds, bool $unpaidOnly, bool $settleableOnly = false): \Illuminate\Database\Query\Builder
    {
        $sales = DB::table('partner_sale_items as i')->join('partner_sales as s', 's.id', '=', 'i.partner_sale_id')
            ->leftJoin('orders as o', 'o.id', '=', 's.order_id')
            ->where('s.partner_account_id', $partner->id)
            // An online sale enters a family's statement only once its order was delivered.
            ->when($settleableOnly, fn ($q) => $q->where(fn ($w) => $w->where('s.channel', 'pos')
                ->orWhereIn('o.status', [\App\Models\Order::STATUS_DELIVERED, \App\Models\Order::STATUS_COMPLETED])))
            ->when($from, fn ($q) => $q->where('s.created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('s.created_at', '<=', $to))
            ->when($familyIds, fn ($q) => $q->whereIn('s.partner_family_id', $familyIds))
            ->when($unpaidOnly, fn ($q) => $q->whereNull('i.partner_settlement_id'))
            ->selectRaw("'sale' as kind, i.id as line_id, s.id as doc_id, s.invoice_number as doc_number, s.partner_family_id as family_id,
                i.partner_family_product_id as product_id, i.name as name, i.qty as qty, i.unit_price as unit_price,
                i.line_total as sales, i.commission_rate as rate, i.commission_amount as commission, i.family_amount as due,
                i.partner_settlement_id as settlement_id, s.created_at as at, s.cashier_name as cashier, s.payment_method as method,
                s.channel as channel, i.zad_commission as zad, s.cashier_shift_id as shift_id");
        $returns = DB::table('partner_return_items as i')->join('partner_returns as r', 'r.id', '=', 'i.partner_return_id')
            ->join('partner_sales as rs', 'rs.id', '=', 'r.partner_sale_id')
            ->where('r.partner_account_id', $partner->id)
            ->when($from, fn ($q) => $q->where('r.created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('r.created_at', '<=', $to))
            ->when($familyIds, fn ($q) => $q->whereIn('r.partner_family_id', $familyIds))
            ->when($unpaidOnly, fn ($q) => $q->whereNull('i.partner_settlement_id'))
            ->selectRaw("'return' as kind, i.id as line_id, r.id as doc_id, r.number as doc_number, r.partner_family_id as family_id,
                i.partner_family_product_id as product_id, i.name as name, 0 - i.qty as qty, i.unit_price as unit_price,
                0 - i.line_total as sales, i.commission_rate as rate, 0 - i.commission_amount as commission, 0 - i.family_amount as due,
                i.partner_settlement_id as settlement_id, r.created_at as at, r.created_by_name as cashier, r.refund_method as method,
                rs.channel as channel, 0 - i.zad_commission as zad, r.cashier_shift_id as shift_id");

        return DB::query()->fromSub($sales->unionAll($returns), 'l');
    }

    /** Per product (and its family): quantity, sales, the partner's share and the family's due. */
    public function summary(PartnerAccount $partner, ?Carbon $from, ?Carbon $to, array $familyIds, bool $unpaidOnly, bool $settleableOnly = false): array
    {
        $rows = $this->ledger($partner, $from, $to, $familyIds, $unpaidOnly, $settleableOnly)
            ->groupBy('family_id', 'product_id', 'name')
            ->selectRaw("family_id, product_id, name, SUM(qty) as qty, SUM(sales) as sales, SUM(commission) as commission, SUM(due) as due,
                MIN(rate) as rate_min, MAX(rate) as rate_max, SUM(CASE WHEN kind = 'return' THEN 0 - sales ELSE 0 END) as returned,
                SUM(CASE WHEN channel = 'online' THEN sales ELSE 0 END) as online_sales, SUM(zad) as zad,
                COUNT(*) as line_count")
            ->get();
        $names = PartnerFamily::query()->whereIn('id', $rows->pluck('family_id')->unique())->pluck('store_name', 'id');
        $products = $rows->map(fn ($r) => [
            'family_id' => (int) $r->family_id, 'family' => $names[$r->family_id] ?? '—',
            'product_id' => $r->product_id ? (int) $r->product_id : null, 'name' => $r->name,
            'qty' => (int) $r->qty, 'sales' => round((float) $r->sales, 2),
            'rate' => (float) $r->rate_min === (float) $r->rate_max ? (float) $r->rate_min : null,
            'commission' => round((float) $r->commission, 2), 'due' => round((float) $r->due, 2),
            'returned' => round((float) $r->returned, 2), 'lines' => (int) $r->line_count,
            'online_sales' => round((float) $r->online_sales, 2), 'zad' => round((float) $r->zad, 2),
        ])->sortBy([['family', 'asc'], ['name', 'asc']])->values();
        $families = $products->groupBy('family_id')->map(fn (Collection $g, $id) => [
            'family_id' => (int) $id, 'family' => $g->first()['family'],
            'qty' => $g->sum('qty'), 'sales' => round($g->sum('sales'), 2),
            'commission' => round($g->sum('commission'), 2), 'due' => round($g->sum('due'), 2),
            'returned' => round($g->sum('returned'), 2), 'lines' => $g->sum('lines'),
        ])->values();

        return [
            'products' => $products,
            'families' => $families,
            'totals' => [
                'qty' => $products->sum('qty'), 'sales' => round($products->sum('sales'), 2),
                'commission' => round($products->sum('commission'), 2), 'due' => round($products->sum('due'), 2),
                'returned' => round($products->sum('returned'), 2), 'lines' => $products->sum('lines'),
                'online_sales' => round($products->sum('online_sales'), 2),
                'pos_sales' => round($products->sum('sales') - $products->sum('online_sales'), 2),
                // ZAD Sync's commission on online sales, owed by the partner; 0 on cashier sales.
                'zad_commission' => round($products->sum('zad'), 2),
                'partner_net_after_zad' => round($products->sum('commission') - $products->sum('zad'), 2),
            ],
        ];
    }

    /** Every sold line, for the monthly PDF: date and time, invoice, family, product, cashier, share, due. */
    public function detail(PartnerAccount $partner, ?Carbon $from, ?Carbon $to, array $familyIds): Collection
    {
        $rows = $this->ledger($partner, $from, $to, $familyIds, false)->orderBy('at')->orderByRaw("CASE WHEN kind = 'sale' THEN 0 ELSE 1 END")->orderBy('line_id')->get();
        $names = PartnerFamily::query()->whereIn('id', $rows->pluck('family_id')->unique())->pluck('store_name', 'id');

        return $rows->map(fn ($r) => [
            'at' => Carbon::parse($r->at)->toIso8601String(), 'kind' => $r->kind, 'invoice_number' => $r->doc_number,
            'family' => $names[$r->family_id] ?? '—', 'cashier' => $r->cashier, 'product' => $r->name,
            'qty' => (int) $r->qty, 'unit_price' => (float) $r->unit_price, 'total' => (float) $r->sales,
            'rate' => (float) $r->rate, 'commission' => (float) $r->commission,
            'due' => (float) $r->due, 'settled' => $r->settlement_id !== null, 'method' => $r->method,
            'channel' => $r->channel, 'zad' => (float) $r->zad,
        ]);
    }

    /** Pays the chosen families everything unpaid in the period. Lines get the settlement, so never twice. */
    public function settle(PartnerAccount $partner, ?Carbon $from, ?Carbon $to, array $familyIds, ?string $note, int $actorId, bool $notifyFamilies = true): PartnerSettlement
    {
        abort_if($familyIds === [], 422, 'اختر أسرة واحدة على الأقل.');
        $own = PartnerFamily::query()->where('partner_account_id', $partner->id)->whereIn('id', $familyIds)->pluck('id')->all();
        abort_if(count($own) !== count(array_unique($familyIds)), 404, 'أسرة غير موجودة.');

        return DB::transaction(function () use ($partner, $from, $to, $own, $note, $actorId, $notifyFamilies): PartnerSettlement {
            PartnerAccount::query()->whereKey($partner->id)->lockForUpdate()->first();
            $summary = $this->summary($partner, $from, $to, $own, true, true);
            abort_if($summary['totals']['lines'] === 0, 409, 'ما فيه مبيعات غير مسوّاة لهذي الأسر في الفترة.');
            // A return after a payment can leave a family owing: it carries to its next statement, never a negative payout.
            // Withdrawals the family already took are netted here, once; an open request blocks the statement.
            foreach ($own as $fid) {
                if (PartnerWithdrawalService::hasOpen($fid)) {
                    abort(409, 'فيه طلب سحب مفتوح لأسرة من الأسر. اعتمده أو ارفضه أول.');
                }
            }
            $summary['families'] = $summary['families']->map(function ($f) {
                $w = PartnerWithdrawalService::unabsorbed((int) $f['family_id']);
                if ($w > 0) {
                    $f['withdrawn'] = round($w, 2);
                    $f['due'] = round($f['due'] - $w, 2);
                }

                return $f;
            });
            $summary['totals']['due'] = round($summary['families']->sum('due'), 2);
            $negative = $summary['families']->first(fn ($f) => $f['due'] < 0);
            if ($negative !== null) {
                abort(409, "صافي «{$negative['family']}» سالب بسبب مرتجعات بعد صرف سابق. يُرحّل لتسويتها القادمة بعد مبيعات جديدة.");
            }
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
            $open = $this->ledger($partner, $from, $to, $own, true, true)->get(['kind', 'line_id']);
            PartnerSaleItem::query()->whereIn('id', $open->where('kind', 'sale')->pluck('line_id'))->update(['partner_settlement_id' => $settlement->id]);
            \App\Models\PartnerReturnItem::query()->whereIn('id', $open->where('kind', 'return')->pluck('line_id'))->update(['partner_settlement_id' => $settlement->id]);
            \App\Models\PartnerSettlementRequest::query()->where('partner_account_id', $partner->id)->whereIn('partner_family_id', $own)
                ->where('status', 'pending')->update(['status' => 'settled', 'partner_settlement_id' => $settlement->id]);
            \App\Models\PartnerSettlementRequest::query()->whereIn('partner_family_id', $own)->whereNotNull('number')->whereNull('absorbed_settlement_id')
                ->whereIn('status', ['paid_awaiting_ack', 'completed'])->update(['absorbed_settlement_id' => $settlement->id]);
            foreach ($notifyFamilies ? $summary['families'] : [] as $f) {
                app(PartnerFamilyNotifier::class)->send($f['family_id'], 'settlement', 'كشف مستحقات جديد: '.number_format($f['due'], 2).' ر.س',
                    "الكشف {$settlement->number} عن {$f['qty']} قطعة. افتحي «مستحقاتي» وراجعيه ووافقي عليه أو اعترضي.");
            }
            app(PartnerFinanceAuditor::class)->log($partner->id, 'settlement.statement_created',
                ['type' => $actorId ? 'partner' : 'family', 'id' => $actorId ?: null, 'name' => $actorId ? \App\Models\User::query()->whereKey($actorId)->value('name') : 'طلب سحب من الأسرة'],
                'partner_settlement', $settlement->id, null,
                ['number' => $settlement->number, 'due' => $summary['totals']['due'], 'families' => $own]);

            return $settlement;
        });
    }

    public function settlementPayload(PartnerSettlement $s): array
    {
        return app(PartnerSettlementService::class)->payload($s);
    }

    /** «المنتج والتكلفة»: per product, the price, the partner's share per unit, the family's, and the totals so far. */
    public function economics(PartnerAccount $partner): array
    {
        $default = (float) ($partner->families_commission_rate ?? 20);
        $sold = $this->ledger($partner, null, null, [], false)->groupBy('product_id')
            ->selectRaw('product_id as id, SUM(qty) as qty, SUM(commission) as profit, SUM(sales) as sales')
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
        $sold = $this->ledger($partner, $from, $to, [], false)->where('kind', 'sale')->groupBy('product_id')
            ->selectRaw('product_id as id, SUM(qty) as qty')->pluck('qty', 'id');
        $returned = $this->ledger($partner, $from, $to, [], false)->where('kind', 'return')->groupBy('product_id')
            ->selectRaw('product_id as id, SUM(0 - qty) as qty')->pluck('qty', 'id');
        $restocked = DB::table('partner_return_items as i')->join('partner_returns as r', 'r.id', '=', 'i.partner_return_id')
            ->where('r.partner_account_id', $partner->id)
            ->when($from, fn ($q) => $q->where('r.created_at', '>=', $from))->when($to, fn ($q) => $q->where('r.created_at', '<=', $to))
            ->groupBy('i.partner_family_product_id')->selectRaw('i.partner_family_product_id as id, SUM(i.restocked_qty) as qty')->pluck('qty', 'id');
        $names = PartnerFamily::query()->where('partner_account_id', $partner->id)->pluck('store_name', 'id');

        return PartnerFamilyProduct::query()->where('partner_account_id', $partner->id)->orderBy('partner_family_id')->orderBy('name')->get()
            ->map(function (PartnerFamilyProduct $p) use ($supply, $sold, $names, $returned, $restocked) {
                $mine = $supply->where('id', $p->id);

                return [
                    'family' => $names[$p->partner_family_id] ?? '—', 'product' => $p->name,
                    'received' => (int) $mine->sum('qty_accepted'), 'rejected' => (int) $mine->sum('qty_rejected'),
                    'reasons' => $mine->where('qty_rejected', '>', 0)->map(fn ($i) => "{$i->number}: {$i->qty_rejected} — {$i->reject_reason}")->values(),
                    'sold' => (int) ($sold[$p->id] ?? 0), 'returned' => (int) ($returned[$p->id] ?? 0),
                    'restocked' => (int) ($restocked[$p->id] ?? 0), 'stock' => (int) $p->stock,
                ];
            })->filter(fn ($r) => $r['received'] + $r['rejected'] + $r['sold'] + $r['returned'] + $r['stock'] > 0)->values()->all();
    }

    /**
     * The family's own money: open (not yet in a statement), in a statement not yet paid, paid to it,
     * and each statement with its review, payout and receipt.
     */
    public function familyDues(PartnerFamily $family): array
    {
        $partner = PartnerAccount::query()->findOrFail($family->partner_account_id);
        $open = (float) $this->ledger($partner, null, null, [$family->id], true)->sum('due')
            - (float) \App\Models\PartnerSettlementRequest::query()->where('partner_family_id', $family->id)->whereNotNull('number')
                ->whereNull('absorbed_settlement_id')->whereIn('status', PartnerWithdrawalService::HOLDING)->sum('amount');
        $workflow = app(PartnerSettlementService::class);
        $settlements = PartnerSettlement::query()->where('partner_account_id', $family->partner_account_id)->latest('id')->limit(200)->get()
            ->filter(fn (PartnerSettlement $s) => collect($s->families)->contains('family_id', $family->id))
            ->map(function (PartnerSettlement $s) use ($family, $workflow) {
                $v = $workflow->familyView($s, $family->id);

                return ['id' => $s->id, 'number' => $s->number, 'status' => $s->status,
                    'from' => $s->period_from?->toDateString(), 'to' => $s->period_to?->toDateString(),
                    'due' => $v['due'], 'sales' => $v['sales'], 'commission' => $v['commission'], 'qty' => $v['qty'], 'returned' => $v['returned'],
                    'at' => $s->created_at?->toIso8601String(), 'statement' => $v['statement'], 'payout' => $v['payout'],
                    'acknowledged_at' => $v['receipt']['signed_at'] ?? null, 'cancel_reason' => $s->cancel_reason];
            })->values();
        $pending = \App\Models\PartnerSettlementRequest::query()->where('partner_family_id', $family->id)->where('status', 'pending')->latest('id')->first();
        $paid = (float) \App\Models\PartnerSettlementPayout::query()->where('partner_family_id', $family->id)->sum('amount');
        $legacy = $settlements->where('status', 'legacy_unverified');
        // Legacy records count as paid only once the family signed its receipt; until then they are shown apart.
        $paid += (float) $legacy->whereNotNull('acknowledged_at')->sum('due');
        $inProcess = $settlements->whereNotIn('status', ['cancelled', 'legacy_unverified'])->whereNull('payout')->sum('due');

        return [
            'unpaid' => round($open, 2),
            'in_process' => round((float) $inProcess, 2),
            'paid' => round($paid, 2),
            'legacy_unverified' => round((float) $legacy->whereNull('acknowledged_at')->sum('due'), 2),
            'settlements' => $settlements,
            'pending_request' => $pending ? ['amount' => (float) $pending->amount, 'at' => $pending->created_at?->toIso8601String()] : null,
            'request_wait_days' => PartnerSettlementService::requestWaitDays(),
            'next_request_at' => $this->nextRequestAt($family)?->toIso8601String(),
        ];
    }

    /** When the family may ask again: N days (admin setting, 5 by default) after its last request or statement. */
    private function nextRequestAt(PartnerFamily $family): ?Carbon
    {
        $lastRequest = \App\Models\PartnerSettlementRequest::query()->where('partner_family_id', $family->id)
            ->whereNotIn('status', ['cancelled', 'rejected'])->max('created_at');
        $lastStatement = PartnerSettlement::query()->where('partner_account_id', $family->partner_account_id)
            ->where('status', '!=', 'cancelled')->latest('id')->limit(200)->get()
            ->filter(fn ($s) => collect($s->families)->contains('family_id', $family->id))->max('created_at');
        $last = collect([$lastRequest ? Carbon::parse($lastRequest) : null, $lastStatement])->filter()->max();
        if (! $last) {
            return null;
        }
        $next = Carbon::parse($last)->addDays(PartnerSettlementService::requestWaitDays());

        return $next->isFuture() ? $next : null;
    }

    /** The family withdraws its own pending request. */
    public function cancelRequest(PartnerFamily $family): void
    {
        $updated = \App\Models\PartnerSettlementRequest::query()->where('partner_family_id', $family->id)->where('status', 'pending')
            ->update(['status' => 'cancelled']);
        abort_if($updated === 0, 404, 'ما عندك طلب تسوية مفتوح.');
    }

    /** «طلب تسوية»: the family asks to be paid what is due now. One open request at a time. */
    public function requestSettlement(PartnerFamily $family, ?string $note): \App\Models\PartnerSettlementRequest
    {
        $due = $this->familyDues($family);
        abort_if($due['pending_request'] !== null, 409, 'عندك طلب تسوية مفتوح، '.PartnerFamilyService::displayName($family->partner_account_id).' يراجعه.');
        abort_if($due['unpaid'] <= 0, 409, 'ما عندك مستحقات غير مسوّاة الحين.');
        if ($due['next_request_at']) {
            abort(409, 'تقدرين تطلبين تسوية جديدة بعد '.$due['request_wait_days'].' أيام من آخر طلب أو كشف، يعني من '
                .Carbon::parse($due['next_request_at'])->timezone('Asia/Riyadh')->format('Y/m/d H:i').'.');
        }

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

    /** The lines a statement covers (sales and returns), for review before approving it. */
    public function statementLines(PartnerSettlement $s, ?int $familyId): array
    {
        $partner = PartnerAccount::query()->findOrFail($s->partner_account_id);
        $rows = $this->ledger($partner, null, null, $familyId ? [$familyId] : [], false)->where('settlement_id', $s->id)->orderBy('at')->orderByRaw("CASE WHEN kind = 'sale' THEN 0 ELSE 1 END")->orderBy('line_id')->get();

        return $rows->map(fn ($r) => [
            'kind' => $r->kind, 'number' => $r->doc_number, 'at' => Carbon::parse($r->at)->toIso8601String(), 'family_id' => (int) $r->family_id,
            'product' => $r->name, 'qty' => (int) $r->qty, 'total' => (float) $r->sales, 'rate' => (float) $r->rate,
            'commission' => (float) $r->commission, 'due' => (float) $r->due,
        ])->values()->all();
    }

    /** Everything the signed receipt PDF needs: both parties, the amount, the payout and both signatures. */
    public function receiptDocument(PartnerSettlement $s, int $familyId): array
    {
        $family = PartnerFamily::query()->findOrFail($familyId);
        $partner = PartnerAccount::query()->findOrFail($s->partner_account_id);

        return [
            'settlement' => ['id' => $s->id, 'number' => $s->number, 'status' => $s->status, 'from' => $s->period_from?->toDateString(),
                'to' => $s->period_to?->toDateString(), 'created_at' => $s->created_at?->toIso8601String(),
                'approved_by' => $s->approved_by_name, 'approved_at' => $s->approved_at?->toIso8601String()],
            'family' => ['store_name' => $family->store_name, 'owner_name' => $family->owner_name, 'fl_number' => $family->fl_number,
                'national_id_last4' => $family->national_id_last4],
            'partner' => ['name' => $partner->brand_name ?: $partner->legal_name, 'legal_name' => $partner->legal_name,
                'unified_number' => $partner->unified_number, 'logo' => $partner->brand_logo],
        ] + app(PartnerSettlementService::class)->familyView($s, $familyId, true);
    }

    /** «إقرار الاستلام»: only after the partner actually paid this family. */
    public function acknowledge(PartnerFamily $family, int $settlementId, string $signature, ?string $ip): \App\Models\PartnerSettlementAck
    {
        return app(PartnerSettlementService::class)->acknowledgeReceipt($family, $settlementId, $signature, $ip);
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
