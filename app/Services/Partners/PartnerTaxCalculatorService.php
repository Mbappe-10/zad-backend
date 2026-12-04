<?php

namespace App\Services\Partners;

use App\Models\PartnerAccount;
use App\Models\PartnerFamily;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * «حاسبة الضريبة والحد السنوي». Indicative only — never a tax ruling.
 *
 * Uses supplies (sales), never profit, over the last 12 rolling months. Each family is a separate seller with
 * its own indicator (it sells through the partner as its agent). The partner's own supplies are its own goods
 * plus its agency commission (the service it sells to the families). Thresholds come from the owner's settings.
 */
class PartnerTaxCalculatorService
{
    public function __construct(
        private readonly PartnerFinanceService $finance,
        private readonly PartnerSettings $settings,
    ) {}

    public function compute(PartnerAccount $partner, ?Carbon $asOf = null): array
    {
        $to = ($asOf ?? now())->copy()->endOfDay();
        $from = $to->copy()->subMonthsNoOverflow(12)->addDay()->startOfDay();
        $r = fn ($v) => round((float) $v, 2);
        $mandatory = $this->settings->number('taxRegistrationThreshold');
        $voluntary = $this->settings->number('taxVoluntaryThreshold');
        $alert = $this->settings->number('taxAlertPercent');

        $l = $this->finance->ledger($partner, $from, $to, [], false);
        $t = DB::query()->fromSub($l, 'l')->selectRaw("
            COALESCE(SUM(sales),0) as sales, COALESCE(SUM(commission),0) as commission, COALESCE(SUM(due),0) as due, COALESCE(SUM(zad),0) as zad,
            COALESCE(SUM(CASE WHEN channel = 'online' THEN sales ELSE 0 END),0) as online,
            COALESCE(SUM(CASE WHEN channel <> 'online' OR channel IS NULL THEN sales ELSE 0 END),0) as pos,
            COALESCE(SUM(CASE WHEN (channel <> 'online' OR channel IS NULL) AND method = 'cash' THEN sales ELSE 0 END),0) as cash,
            COALESCE(SUM(CASE WHEN (channel <> 'online' OR channel IS NULL) AND method <> 'cash' THEN sales ELSE 0 END),0) as card,
            COALESCE(SUM(CASE WHEN settlement_id IS NULL THEN due ELSE 0 END),0) as unsettled")->first();

        $paid = (float) DB::table('partner_settlement_payouts as p')->join('partner_settlements as s', 's.id', '=', 'p.partner_settlement_id')
            ->where('s.partner_account_id', $partner->id)->whereBetween('p.paid_at', [$from, $to])->sum('p.amount');
        $inProcess = (float) DB::table('partner_settlements')->where('partner_account_id', $partner->id)
            ->whereIn('status', ['awaiting_families', 'families_approved', 'approved', 'partially_paid'])->sum('family_total');
        $wallet = DB::table('wallets')->where('owner_type', \App\Models\ProductiveFamily::class)->where('owner_id', $partner->productive_family_id)->first();

        // The partner's own goods: its receipts, without the families' goods it sold online as their agent.
        $receipts = (float) DB::table('sale_receipts')->where('productive_family_id', $partner->productive_family_id)
            ->where('status', 'paid')->whereBetween('issued_at', [$from, $to])->sum('total');
        $ownGoods = max(0.0, $receipts - (float) $t->online);
        $estimates = DB::table('partner_tax_estimates')->where('partner_account_id', $partner->id)
            ->whereBetween('month', [$from->toDateString(), $to->toDateString()])->get();
        $partnerExternal = (float) $estimates->whereNull('partner_family_id')->where('kind', 'external')->sum('amount');
        $partnerExpected = (float) $estimates->whereNull('partner_family_id')->where('kind', 'expected')->sum('amount');
        $partnerSupplies = $ownGoods + ((float) $t->commission) + $partnerExternal;

        $byFamily = DB::query()->fromSub($l, 'l')->groupBy('family_id')
            ->selectRaw('family_id, COALESCE(SUM(sales),0) as sales')->pluck('sales', 'family_id');
        $families = PartnerFamily::query()->where('partner_account_id', $partner->id)->orderBy('store_name')->get(['id', 'store_name', 'vat_number']);
        $familyRows = $families->map(function ($f) use ($byFamily, $estimates, $mandatory, $voluntary, $alert, $r) {
            $sales = (float) ($byFamily[$f->id] ?? 0);
            $external = (float) $estimates->where('partner_family_id', $f->id)->where('kind', 'external')->sum('amount');
            $expected = (float) $estimates->where('partner_family_id', $f->id)->where('kind', 'expected')->sum('amount');

            return ['family_id' => $f->id, 'family' => $f->store_name, 'vat_registered' => (bool) $f->vat_number,
                'sales_through_partner' => $r($sales), 'external_supplies' => $r($external), 'expected_supplies' => $r($expected)]
                + $this->indicator($sales + $external, $expected, $mandatory, $voluntary, $alert);
        })->values();

        return [
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'basis' => 'rolling_12_months'],
            'thresholds' => ['mandatory' => $mandatory, 'voluntary' => $voluntary, 'alert_percent' => $alert],
            'totals' => [
                'total_sales' => $r($t->sales), 'pos_sales' => $r($t->pos), 'cash_sales' => $r($t->cash), 'card_sales' => $r($t->card),
                'online_sales' => $r($t->online), 'partner_commission' => $r($t->commission), 'zad_commission' => $r($t->zad),
                'families_due' => $r($t->due), 'partner_net' => $r($t->commission - $t->zad),
                'wallet_balance' => $r(($wallet->pending_balance ?? 0) + ($wallet->available_balance ?? 0)),
                'in_settlement' => $r($inProcess), 'paid_to_families' => $r($paid), 'remaining_to_families' => $r($t->unsettled),
            ],
            'partner' => ['own_goods' => $r($ownGoods), 'agency_commission' => $r($t->commission), 'external_supplies' => $r($partnerExternal),
                'expected_supplies' => $r($partnerExpected)] + $this->indicator($partnerSupplies, $partnerExpected, $mandatory, $voluntary, $alert),
            'families' => $familyRows,
            'estimates' => $estimates->map(fn ($e) => ['id' => $e->id, 'family_id' => $e->partner_family_id, 'kind' => $e->kind,
                'label' => $e->label, 'amount' => (float) $e->amount, 'month' => $e->month])->values(),
            'disclaimer' => 'حسبة استرشادية من سجلات زاد سينك للـ 12 شهراً الأخيرة؛ تُحسب على التوريدات (المبيعات) لا على صافي الربح، وليست اعتماداً ضريبياً رسمياً. راجع هيئة الزكاة والضريبة والجمارك أو مستشارك.',
        ];
    }

    /** Where a seller stands against the registration thresholds (current, and with expected supplies). */
    public function indicator(float $supplies, float $expected, float $mandatory, float $voluntary, float $alert): array
    {
        $projected = $supplies + $expected;
        $level = match (true) {
            $supplies >= $mandatory => 'mandatory_reached',
            $projected >= $mandatory => 'mandatory_expected',
            $supplies >= $mandatory * $alert / 100 => 'approaching_mandatory',
            $supplies >= $voluntary => 'voluntary_eligible',
            default => 'below',
        };

        return [
            'supplies' => round($supplies, 2), 'projected' => round($projected, 2),
            'percent_of_mandatory' => $mandatory > 0 ? round($supplies * 100 / $mandatory, 1) : 0,
            'remaining_to_mandatory' => round(max(0, $mandatory - $supplies), 2),
            'level' => $level, 'alert' => in_array($level, ['mandatory_reached', 'mandatory_expected', 'approaching_mandatory'], true),
        ];
    }

    public const LABELS = [
        'total_sales' => 'إجمالي المبيعات',
        'pos_sales' => 'مبيعات الكاشير',
        'cash_sales' => 'المبيعات النقدية',
        'card_sales' => 'مبيعات الشبكة',
        'online_sales' => 'مبيعات المتجر الإلكتروني',
        'partner_commission' => 'عمولات الشريك',
        'zad_commission' => 'عمولات زاد سينك',
        'families_due' => 'مستحقات الأسر',
        'partner_net' => 'صافي حصة الشريك',
        'wallet_balance' => 'رصيد المحفظة',
        'in_settlement' => 'قيد التسوية',
        'paid_to_families' => 'المصروف للأسر',
        'remaining_to_families' => 'المتبقي للأسر',
    ];

    public const LEVELS = ['below' => 'تحت الحد الاختياري', 'voluntary_eligible' => 'تجاوز الحد الاختياري',
        'approaching_mandatory' => 'يقترب من الحد الإلزامي', 'mandatory_expected' => 'متوقع يتجاوز الحد الإلزامي',
        'mandatory_reached' => 'تجاوز الحد الإلزامي'];

    /** The same figures as a real Excel workbook: summary, families, partner. */
    public function xlsx(array $c): string
    {
        $summary = [['البند', 'القيمة (ر.س)']];
        foreach ($c['totals'] as $k => $v) {
            $summary[] = [self::LABELS[$k] ?? $k, (float) $v];
        }
        $summary[] = ['الفترة', $c['period']['from'].' ← '.$c['period']['to']];
        $summary[] = ['حد التسجيل الإلزامي', (float) $c['thresholds']['mandatory']];
        $summary[] = ['حد التسجيل الاختياري', (float) $c['thresholds']['voluntary']];
        $summary[] = ['ملاحظة', $c['disclaimer']];
        $families = [['الأسرة', 'مبيعات عبر الشريك', 'توريدات خارجية', 'توريدات متوقعة', 'التوريدات', 'المتوقع الإجمالي', '% من الحد الإلزامي', 'المتبقي للحد', 'الحالة', 'مسجلة ضريبياً']];
        foreach ($c['families'] as $f) {
            $families[] = [$f['family'], (float) $f['sales_through_partner'], (float) $f['external_supplies'], (float) $f['expected_supplies'],
                (float) $f['supplies'], (float) $f['projected'], (float) $f['percent_of_mandatory'], (float) $f['remaining_to_mandatory'],
                self::LEVELS[$f['level']] ?? $f['level'], $f['vat_registered'] ? 'نعم' : 'لا'];
        }
        $p = $c['partner'];
        $partner = [['البند', 'القيمة'], ['بضاعة الشريك', (float) $p['own_goods']], ['عمولة الوكالة', (float) $p['agency_commission']],
            ['توريدات خارجية', (float) $p['external_supplies']], ['توريدات متوقعة', (float) $p['expected_supplies']],
            ['التوريدات', (float) $p['supplies']], ['% من الحد الإلزامي', (float) $p['percent_of_mandatory']], ['الحالة', self::LEVELS[$p['level']] ?? $p['level']]];

        return PartnerXlsx::build(['الملخص' => $summary, 'الأسر' => $families, 'الشريك' => $partner]);
    }

    /** CSV (opens in Excel) of the same figures. */
    public function csv(array $c): string
    {
        $rows = [['البند', 'القيمة']];
        foreach ($c['totals'] as $k => $v) {
            $rows[] = [$k, $v];
        }
        $rows[] = [];
        $rows[] = ['الأسرة', 'مبيعات عبر الشريك', 'توريدات خارجية', 'متوقعة', 'التوريدات', 'نسبة الحد الإلزامي %', 'الحالة'];
        foreach ($c['families'] as $f) {
            $rows[] = [$f['family'], $f['sales_through_partner'], $f['external_supplies'], $f['expected_supplies'], $f['supplies'], $f['percent_of_mandatory'], $f['level']];
        }
        $rows[] = [];
        $rows[] = ['الشريك', '', '', '', $c['partner']['supplies'], $c['partner']['percent_of_mandatory'], $c['partner']['level']];
        $rows[] = ['الفترة', $c['period']['from'].' → '.$c['period']['to']];
        $rows[] = [$c['disclaimer']];

        return self::toCsv($rows);
    }

    public static function toCsv(array $rows): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'".$v : $v, $row));
        }
        rewind($out);

        return (string) stream_get_contents($out);
    }
}
