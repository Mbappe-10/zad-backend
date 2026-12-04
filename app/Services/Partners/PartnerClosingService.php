<?php

namespace App\Services\Partners;

use App\Models\PartnerAccount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * P3 — reconciliation and closing.
 *
 * A closing freezes a snapshot of the period (with a SHA-256 of it) and the counted cash / card against the
 * books; differences are shown, never silently fixed. After a month is closed its original records refuse
 * edits; any correction is a new, dated adjustment that names its reason (and returns stay credit notes).
 */
class PartnerClosingService
{
    public function __construct(private readonly PartnerFinanceService $finance) {}

    /** Cash vs network vs online, agency collections by family, and the commission / dues cross-check. */
    public function reconcile(PartnerAccount $partner, Carbon $from, Carbon $to, ?string $cashier = null, ?int $shiftId = null): array
    {
        $r = fn ($v) => round((float) $v, 2);
        $l = DB::query()->fromSub($this->finance->ledger($partner, $from, $to, [], false), 'l')
            ->when($shiftId, fn ($q) => $q->where('shift_id', $shiftId))
            ->when($cashier && ! $shiftId, fn ($q) => $q->where('cashier', $cashier));
        $by = (clone $l)->groupBy('channel', 'method', 'kind')
            ->selectRaw("COALESCE(channel,'pos') as channel, COALESCE(method,'') as method, kind, SUM(sales) as sales, COUNT(*) as lines")->get();
        $sum = fn ($f) => $r($by->filter($f)->sum('sales'));
        $books = [
            'cash' => $sum(fn ($x) => $x->channel !== 'online' && $x->method === 'cash'),
            'card' => $sum(fn ($x) => $x->channel !== 'online' && $x->method !== 'cash'),
            'online' => $sum(fn ($x) => $x->channel === 'online'),
            'returns' => $sum(fn ($x) => $x->kind === 'return'),
        ];
        $books['total'] = $r($books['cash'] + $books['card'] + $books['online']);

        $families = (clone $l)->groupBy('family_id')->selectRaw('family_id, SUM(sales) as collected, SUM(commission) as commission, SUM(due) as due, SUM(zad) as zad')->get();
        $names = DB::table('partner_families')->whereIn('id', $families->pluck('family_id'))->pluck('store_name', 'id');
        $agency = $families->map(fn ($f) => ['family_id' => (int) $f->family_id, 'family' => $names[$f->family_id] ?? '—',
            'collected_on_behalf' => $r($f->collected), 'partner_commission' => $r($f->commission), 'family_due' => $r($f->due), 'zad' => $r($f->zad)])->values();

        // Every line must split exactly: sales = partner commission + family due (to the halala).
        $mismatches = (clone $l)->whereRaw('ABS(sales - commission - due) > 0.009')->get(['kind', 'doc_number', 'name', 'sales', 'commission', 'due']);

        // Online agency documents against the order lines they came from.
        $online = DB::table('partner_sales as s')->where('s.partner_account_id', $partner->id)->where('s.channel', 'online')
            ->whereBetween('s.created_at', [$from, $to])->groupBy('s.order_id')->selectRaw('s.order_id, SUM(s.total) as docs')->get();
        $orderLines = DB::table('order_items as oi')->join('products as p', 'p.id', '=', 'oi.product_id')
            ->whereIn('oi.order_id', $online->pluck('order_id'))->whereNotNull('p.partner_family_product_id')
            ->groupBy('oi.order_id')->selectRaw('oi.order_id, SUM(oi.total) as lines')->pluck('lines', 'order_id');
        $onlineGaps = $online->filter(fn ($o) => abs((float) $o->docs - (float) ($orderLines[$o->order_id] ?? 0)) > 0.009)
            ->map(fn ($o) => ['order_id' => (int) $o->order_id, 'documents' => $r($o->docs), 'order_lines' => $r($orderLines[$o->order_id] ?? 0)])->values();

        return [
            'period' => ['from' => $from->toDateTimeString(), 'to' => $to->toDateTimeString(), 'cashier' => $cashier, 'shift_id' => $shiftId],
            'books' => $books, 'agency' => $agency,
            'totals' => ['collected_on_behalf' => $r($agency->sum('collected_on_behalf')), 'partner_commission' => $r($agency->sum('partner_commission')),
                'family_due' => $r($agency->sum('family_due')), 'zad' => $r($agency->sum('zad'))],
            'checks' => ['line_split_mismatches' => $mismatches, 'online_document_gaps' => $onlineGaps,
                'ok' => $mismatches->isEmpty() && $onlineGaps->isEmpty()],
        ];
    }

    /** The partner's own cashier shift (from the existing shift system), closed by the cashier first. */
    public function shift(PartnerAccount $partner, int $shiftId): \App\Models\CashierShift
    {
        $shift = \App\Models\CashierShift::query()->whereKey($shiftId)
            ->whereIn('store_id', DB::table('stores')->where('productive_family_id', $partner->productive_family_id)->pluck('id'))->first();
        abort_unless($shift !== null, 404, 'الوردية مو من كاشير متجرك.');
        abort_if($shift->closed_at === null, 422, 'الوردية لسا مفتوحة. اقفلها من الكاشير أول.');

        return $shift;
    }

    public function shifts(PartnerAccount $partner): array
    {
        $closed = DB::table('partner_closings')->where('partner_account_id', $partner->id)->whereNotNull('cashier_shift_id')->pluck('cashier_shift_id')->all();

        return \App\Models\CashierShift::query()
            ->whereIn('store_id', DB::table('stores')->where('productive_family_id', $partner->productive_family_id)->pluck('id'))
            ->latest('id')->limit(60)->get(['id', 'staff_name', 'opened_at', 'closed_at'])
            ->map(fn ($s) => ['id' => $s->id, 'staff_name' => $s->staff_name, 'opened_at' => $s->opened_at?->toDateTimeString(),
                'closed_at' => $s->closed_at?->toDateTimeString(), 'partner_closed' => in_array($s->id, $closed)])->all();
    }

    public function close(PartnerAccount $partner, string $kind, Carbon $from, Carbon $to, ?float $cash, ?float $card, ?string $note, ?string $cashier, string $actor, ?int $shiftId = null): array
    {
        if (! in_array($kind, ['shift', 'day', 'month'], true) || $to->lte($from)) {
            throw ValidationException::withMessages(['kind' => ['فترة الإغلاق غير صحيحة.']]);
        }
        if ($to->isFuture() && $kind !== 'shift') {
            throw ValidationException::withMessages(['to' => ['ما يتقفل يوم أو شهر قبل ما ينتهي.']]);
        }

        return DB::transaction(function () use ($partner, $kind, $from, $to, $cash, $card, $note, $cashier, $actor, $shiftId): array {
            PartnerAccount::query()->whereKey($partner->id)->lockForUpdate()->first();
            $dup = $shiftId
                ? DB::table('partner_closings')->where('partner_account_id', $partner->id)->where('cashier_shift_id', $shiftId)->exists()
                : DB::table('partner_closings')->where('partner_account_id', $partner->id)->where('kind', $kind)->whereNull('cashier_shift_id')
                    ->where('period_start', $from)->where(fn ($q) => $cashier ? $q->where('cashier_name', $cashier) : $q->whereNull('cashier_name'))->exists();
            if ($dup) {
                throw ValidationException::withMessages(['kind' => ['هذي الفترة مقفلة من قبل. أي تصحيح يكون بقيد تسوية موثّق.']]);
            }
            $rec = $this->reconcile($partner, $from, $to, $cashier, $shiftId);
            $diffCash = $cash === null ? 0 : round($cash - $rec['books']['cash'], 2);
            $diffCard = $card === null ? 0 : round($card - $rec['books']['card'], 2);
            $payload = json_encode([$partner->id, $kind, $from->toDateTimeString(), $to->toDateTimeString(), $cashier, $rec['books'], $rec['totals'], $cash, $card], JSON_UNESCAPED_UNICODE);
            $id = DB::table('partner_closings')->insertGetId([
                'partner_account_id' => $partner->id, 'kind' => $kind, 'period_start' => $from, 'period_end' => $to, 'cashier_name' => $cashier, 'cashier_shift_id' => $shiftId,
                'totals' => json_encode(['books' => $rec['books'], 'totals' => $rec['totals'], 'checks_ok' => $rec['checks']['ok']], JSON_UNESCAPED_UNICODE),
                'counted_cash' => $cash, 'counted_card' => $card, 'diff_cash' => $diffCash, 'diff_card' => $diffCard,
                'note' => $note ? mb_substr($note, 0, 500) : null, 'hash' => hash('sha256', (string) $payload), 'closed_by_name' => $actor,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            app(PartnerFinanceAuditor::class)->log($partner->id, 'closing.'.$kind, ['type' => 'partner', 'id' => null, 'name' => $actor], 'closing', $id,
                null, ['books' => $rec['books'], 'diff_cash' => $diffCash, 'diff_card' => $diffCard], $note);

            return $this->row(DB::table('partner_closings')->find($id)) + ['reconciliation' => $rec];
        });
    }

    public function adjust(PartnerAccount $partner, array $d, string $actor): array
    {
        $closing = isset($d['closing_id']) ? DB::table('partner_closings')->where('partner_account_id', $partner->id)->where('id', $d['closing_id'])->first() : null;
        abort_if(isset($d['closing_id']) && ! $closing, 404);
        if (! empty($d['family_id'])) {
            abort_unless(DB::table('partner_families')->where('partner_account_id', $partner->id)->where('id', $d['family_id'])->exists(), 404);
        }
        $id = DB::table('partner_adjustments')->insertGetId([
            'partner_account_id' => $partner->id, 'partner_closing_id' => $closing?->id, 'partner_family_id' => $d['family_id'] ?? null,
            'kind' => $d['kind'], 'amount' => round((float) $d['amount'], 2), 'reason' => mb_substr(trim($d['reason']), 0, 500),
            'reference' => $d['reference'] ?? null, 'created_by_name' => $actor, 'created_at' => now(), 'updated_at' => now(),
        ]);
        app(PartnerFinanceAuditor::class)->log($partner->id, 'adjustment.created', ['type' => 'partner', 'id' => null, 'name' => $actor], 'adjustment', $id,
            null, ['kind' => $d['kind'], 'amount' => (float) $d['amount'], 'closing_id' => $closing?->id], $d['reason']);

        return (array) DB::table('partner_adjustments')->find($id);
    }

    /**
     * Statement import for review: rows of date, amount, reference (CSV text). Matched against online payment
     * references, payout references and same-day card totals. The file itself is not kept; only its hash and result.
     */
    public function importStatement(PartnerAccount $partner, string $csv, string $source, string $actor): array
    {
        $rows = collect(preg_split('/\r?\n/', trim(preg_replace('/^\xEF\xBB\xBF/', '', $csv))))->filter()->map(fn ($line) => str_getcsv($line))
            ->filter(fn ($c) => count($c) >= 2 && is_numeric(str_replace(',', '', $c[1])))->values();
        abort_if($rows->isEmpty() || $rows->count() > 5000, 422, 'الملف لازم يحتوي من 1 إلى 5000 سطر: التاريخ، المبلغ، المرجع.');
        $refs = DB::table('partner_sales')->where('partner_account_id', $partner->id)->whereNotNull('payment_reference')->pluck('total', 'payment_reference');
        $payouts = DB::table('partner_settlement_payouts as p')->join('partner_settlements as s', 's.id', '=', 'p.partner_settlement_id')
            ->where('s.partner_account_id', $partner->id)->whereNotNull('p.reference')->pluck('p.amount', 'p.reference');
        $matched = 0;
        $unmatched = [];
        foreach ($rows as $c) {
            $amount = round((float) str_replace(',', '', $c[1]), 2);
            $ref = trim((string) ($c[2] ?? ''));
            $hit = ($ref !== '' && isset($refs[$ref]) && abs((float) $refs[$ref] - $amount) < 0.01)
                || ($ref !== '' && isset($payouts[$ref]) && abs(abs((float) $payouts[$ref]) - abs($amount)) < 0.01);
            if (! $hit && ($day = strtotime((string) $c[0]))) {
                $books = $this->reconcile($partner, Carbon::createFromTimestamp($day)->startOfDay(), Carbon::createFromTimestamp($day)->endOfDay())['books'];
                $hit = abs($books['card'] - $amount) < 0.01;
            }
            $hit ? $matched++ : $unmatched[] = ['date' => $c[0], 'amount' => $amount, 'reference' => $ref];
        }
        $id = DB::table('partner_statement_imports')->insertGetId([
            'partner_account_id' => $partner->id, 'source' => mb_substr($source, 0, 60), 'rows_count' => $rows->count(), 'matched' => $matched,
            'unmatched' => json_encode(array_slice($unmatched, 0, 500), JSON_UNESCAPED_UNICODE), 'sha256' => hash('sha256', $csv),
            'uploaded_by_name' => $actor, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['id' => $id, 'rows' => $rows->count(), 'matched' => $matched, 'unmatched' => $unmatched];
    }

    public function list(PartnerAccount $partner): array
    {
        return [
            'shifts' => $this->shifts($partner),
            'closings' => DB::table('partner_closings')->where('partner_account_id', $partner->id)->latest('period_start')->limit(200)->get()->map(fn ($c) => $this->row($c)),
            'adjustments' => DB::table('partner_adjustments')->where('partner_account_id', $partner->id)->latest('id')->limit(200)->get(),
            'imports' => DB::table('partner_statement_imports')->where('partner_account_id', $partner->id)->latest('id')->limit(50)
                ->get(['id', 'source', 'rows_count', 'matched', 'created_at', 'uploaded_by_name']),
        ];
    }

    /** True when the record's date falls inside a closed month of its partner. */
    public static function isLocked(int $partnerId, $at): bool
    {
        return $at !== null && DB::table('partner_closings')->where('partner_account_id', $partnerId)->where('kind', 'month')
            ->where('period_start', '<=', $at)->where('period_end', '>=', $at)->exists();
    }

    private function row(object $c): array
    {
        return ['id' => $c->id, 'kind' => $c->kind, 'shift_id' => $c->cashier_shift_id ?? null, 'from' => $c->period_start, 'to' => $c->period_end, 'cashier' => $c->cashier_name,
            'totals' => json_decode((string) $c->totals, true), 'counted_cash' => $c->counted_cash, 'counted_card' => $c->counted_card,
            'diff_cash' => (float) $c->diff_cash, 'diff_card' => (float) $c->diff_card, 'note' => $c->note, 'hash' => $c->hash,
            'closed_by' => $c->closed_by_name, 'closed_at' => $c->created_at];
    }
}
