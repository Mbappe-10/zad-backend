<?php

namespace App\Services\App\ZadAi;

use App\Models\SaleReceipt;
use App\Models\Store;
use App\Services\App\CashierBillService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «زاد AI» batches 2–3: profit, goal, tax, shop check, forecast, why sales dropped, absent
 * customers, devices/branches, menu engineering, items bought together, pricing, one-line status.
 * Same rule as ZadAiReports: one store id from the signed-in context, read-only.
 */
final class ZadAiInsights
{
    private ZadAiReports $r;

    public function __construct(private readonly Store $store)
    {
        $this->r = new ZadAiReports((int) $store->id);
    }

    private static function m(float $v): string
    {
        return ZadAiService::money($v);
    }

    private function billsNet(Carbon $from, Carbon $to): array
    {
        if (! Schema::hasTable('cashier_bills')) {
            return ['purchase' => 0.0, 'expense' => 0.0];
        }
        $rows = DB::table('cashier_bills')->where('store_id', $this->store->id)->where('status', '!=', 'rejected')
            ->whereBetween('invoice_at', [$from->copy()->utc(), $to->copy()->utc()])->get(['kind', 'total', 'vat_amount']);

        return [
            'purchase' => round((float) $rows->where('kind', 'purchase')->sum(fn ($b) => (float) $b->total - (float) $b->vat_amount), 2),
            'expense' => round((float) $rows->where('kind', 'expense')->sum(fn ($b) => (float) $b->total - (float) $b->vat_amount), 2),
        ];
    }

    // ------------------------------------------------------------------ money

    public function profit(Carbon $now): array
    {
        $s = ZadAiSettings::get((int) $this->store->id);
        $from = $now->copy()->startOfMonth();
        $to = $now->copy()->endOfDay();
        $sum = $this->r->summary($from, $to);
        $salesNet = round($sum['net'] - $sum['vat'], 2);
        $bills = $this->billsNet($from, $to);
        $fixed = ZadAiSettings::fixedTotal($s);
        $daysIn = $now->daysInMonth;
        $elapsed = $now->day;
        $fixedSoFar = round($fixed * $elapsed / $daysIn, 2);
        $profit = round($salesNet - $bills['purchase'] - $bills['expense'] - $fixedSoFar, 2);
        $monthCosts = round($fixed + $bills['purchase'] + $bills['expense'], 2);
        $remaining = max(0, round($monthCosts - $salesNet, 2));
        $progress = $monthCosts > 0 ? min(100, (int) round($salesNet / $monthCosts * 100)) : null;

        $rows = [
            ['k' => 'المبيعات (بدون الضريبة وبعد المرتجعات)', 'v' => self::m($salesNet)],
            ['k' => 'المشتريات المسجّلة', 'v' => self::m($bills['purchase'])],
            ['k' => 'المصروفات المسجّلة', 'v' => self::m($bills['expense'])],
            ['k' => 'المصاريف الثابتة لين اليوم ('.$elapsed.' من '.$daysIn.' يوم)', 'v' => self::m($fixedSoFar), 'hint' => $fixed > 0 ? 'الشهر كامل '.self::m($fixed) : 'ما سجّلتها للحين'],
            ['k' => $profit >= 0 ? 'صافي الربح التقريبي' : 'الخسارة التقريبية', 'v' => self::m(abs($profit)), 'hint' => $profit >= 0 ? '↑ رابح' : '↓ لسه تحت التكاليف'],
        ];
        $tips = [];
        if ($fixed <= 0) {
            $tips[] = ['icon' => '⚙️', 'text' => 'ما سجّلت مصاريفك الثابتة (الإيجار، الرواتب، الكهرباء).', 'tip' => 'سجّلها مرة وحدة من إعدادات زاد AI، وأحسب لك الربح الحقيقي.'];
        }
        $note = $progress === null ? 'سجّل مصاريفك الثابتة وفواتيرك عشان أقدر أحسب نقطة التعادل.'
            : ($remaining > 0 ? 'باقي '.self::m($remaining).' مبيعات وتغطي تكاليف الشهر كاملة ('.$progress.'٪ تم).' : 'غطّيت تكاليف الشهر المسجّلة ✓ وكل بيعة بعدها ربح.');

        return [
            'title' => $profit >= 0 ? 'هالشهر: رابح تقريباً '.self::m($profit) : 'هالشهر: لسه تحت التكاليف',
            'rows' => $rows,
            'progress' => $progress,
            'tips' => array_merge($tips, $this->goalTip($s, $sum['total'], $now)),
            'note' => $note,
            'source' => 'تقريبي: من مبيعاتك وفواتير المشتريات والمصروفات المصوّرة ومصاريفك الثابتة. ما يشمل تكلفة المنتجات اللي ما لها فاتورة.',
            'actions' => [['label' => 'إعدادات المصاريف والهدف', 'target' => 'zad_ai_settings'], ['label' => 'فواتير المشتريات', 'target' => 'bills']],
            'chips' => ['هدف الشهر', 'طمّني على الضريبة', 'فحص المحل'],
            'pdf' => true,
        ];
    }

    private function goalTip(array $s, float $monthSales, Carbon $now): array
    {
        $goal = (float) $s['goal_monthly'];
        if ($goal <= 0) {
            return [];
        }
        $left = max(0, $goal - $monthSales);
        $daysLeft = max(1, $now->daysInMonth - $now->day + 1);

        return [['icon' => '🎯', 'text' => 'هدفك '.self::m($goal).': حققت '.min(100, (int) round($monthSales / $goal * 100)).'٪.',
            'tip' => $left > 0 ? 'تحتاج تقريباً '.self::m(round($left / $daysLeft)).' يومياً عشان توصل.' : 'وصلت هدفك 🎉']];
    }

    public function goal(Carbon $now): array
    {
        $s = ZadAiSettings::get((int) $this->store->id);
        $goal = (float) $s['goal_monthly'];
        $sum = $this->r->summary($now->copy()->startOfMonth(), $now->copy()->endOfDay());
        if ($goal <= 0) {
            return ['title' => 'ما حطيت هدف للشهر', 'note' => 'حط هدف مبيعات شهري من إعدادات زاد AI، وأتابعه معك كل يوم.',
                'rows' => [['k' => 'مبيعاتك هالشهر لين الحين', 'v' => self::m($sum['total'])]],
                'actions' => [['label' => 'حط الهدف', 'target' => 'zad_ai_settings']], 'chips' => ['هل أنا رابح؟']];
        }
        $pct = min(100, (int) round($sum['total'] / $goal * 100));
        $daysLeft = max(1, $now->daysInMonth - $now->day + 1);
        $left = max(0, $goal - $sum['total']);
        $pace = $now->day > 0 ? $sum['total'] / $now->day * $now->daysInMonth : 0;

        return [
            'title' => '🎯 حققت '.$pct.'٪ من هدف الشهر',
            'progress' => $pct,
            'rows' => [
                ['k' => 'الهدف', 'v' => self::m($goal)],
                ['k' => 'المحقق', 'v' => self::m($sum['total'])],
                ['k' => 'الباقي', 'v' => self::m($left)],
                ['k' => 'المطلوب يومياً', 'v' => self::m(round($left / $daysLeft))],
                ['k' => 'لو كملت بنفس المعدل', 'v' => self::m(round($pace)), 'hint' => $pace >= $goal ? '↑ بتوصل الهدف' : '↓ أقل من الهدف'],
            ],
            'note' => $left <= 0 ? 'وصلت هدفك 🎉 ارفعه الشهر الجاي.' : ($pace >= $goal ? 'ماشي صح، كمّل كذا.' : 'تحتاج تزيد شوي: جرّب عرض على أكثر منتج ينطلب وقت الزحمة.'),
            'chips' => ['هل أنا رابح؟', 'وش أجهّز بكرة؟'],
        ];
    }

    public function tax(Carbon $now): array
    {
        $qStartMonth = intdiv($now->month - 1, 3) * 3 + 1;
        $from = $now->copy()->setDate($now->year, $qStartMonth, 1)->startOfDay();
        $qEnd = $from->copy()->addMonths(3)->subDay()->endOfDay();
        $due = $qEnd->copy()->addDay()->endOfMonth();
        $to = $now->copy()->endOfDay();
        $output = round((float) SaleReceipt::query()->where('store_id', $this->store->id)->where('status', 'paid')
            ->whereBetween('issued_at', [$from->copy()->utc(), $to->copy()->utc()])->sum('vat_amount'), 2);
        $retVat = Schema::hasTable('sale_returns') ? round((float) DB::table('sale_returns')->where('store_id', $this->store->id)
            ->whereBetween('issued_at', [$from->copy()->utc(), $to->copy()->utc()])->sum('vat_amount'), 2) : 0.0;
        $input = 0.0;
        $missingVat = 0;
        $pending = 0;
        if (Schema::hasTable('cashier_bills')) {
            $bills = DB::table('cashier_bills')->where('store_id', $this->store->id)->where('status', '!=', 'rejected')
                ->whereBetween('invoice_at', [$from->copy()->utc(), $to->copy()->utc()])->get();
            $input = round((float) $bills->where('status', 'approved')->filter(fn ($b) => CashierBillService::claimable($b))->sum('vat_amount'), 2);
            $missingVat = $bills->filter(fn ($b) => (float) $b->vat_amount > 0 && ! CashierBillService::validVat($b->supplier_vat))->count();
            $pending = $bills->where('status', 'pending')->count();
        }
        $net = round($output - $retVat - $input, 2);
        $registered = (string) ($this->store->vat_number ?? '') !== '';
        $daysToDue = (int) $now->copy()->startOfDay()->diffInDays($due->copy()->startOfDay(), false);
        $tips = [];
        if ($missingVat > 0) {
            $tips[] = ['icon' => '🧾', 'text' => $missingVat.' فاتورة مشتريات فيها ضريبة بدون رقم ضريبي صحيح للمورد، فضريبتها ما تنخصم.', 'tip' => 'اطلب من المورد فاتورة ضريبية فيها رقمه.'];
        }
        if ($pending > 0) {
            $tips[] = ['icon' => '⏳', 'text' => $pending.' فاتورة تنتظر اعتمادك، وضريبتها ما تنحسب لين تعتمدها.', 'tip' => 'اعتمدها من «فواتير المشتريات».'];
        }

        return [
            'title' => $registered ? 'ضريبة هالربع المستحقة تقريباً '.self::m(max(0, $net)) : 'محلك مو مسجّل رقم ضريبي في الكاشير',
            'rows' => [
                ['k' => 'الربع', 'v' => $from->format('j/n').' – '.$qEnd->format('j/n/Y')],
                ['k' => 'ضريبة المبيعات', 'v' => self::m($output)],
                ['k' => 'ناقص ضريبة المرتجعات', 'v' => self::m($retVat)],
                ['k' => 'ناقص ضريبة المشتريات المعتمدة', 'v' => self::m($input)],
                ['k' => $net >= 0 ? 'المستحقة تقريباً' : 'رصيد لك تقريباً', 'v' => self::m(abs($net))],
                ['k' => 'آخر موعد للإقرار', 'v' => $due->format('j/n/Y'), 'hint' => $daysToDue >= 0 ? 'باقي '.$daysToDue.' يوم' : null],
            ],
            'tips' => $tips,
            'note' => $registered ? 'الرقم تقديري من سجل محلك. الملف الضريبي الكامل جاهز في «الملف الضريبي».' : 'لو محلك مسجّل في الضريبة، أضف الرقم الضريبي من إعدادات الكاشير.',
            'source' => 'الموعد على افتراض إقرار ربع سنوي (آخر يوم من الشهر اللي بعد الربع). تأكد من نظام هيئة الزكاة لمنشأتك.',
            'actions' => [['label' => 'الملف الضريبي', 'target' => 'tax_file'], ['label' => 'فواتير المشتريات', 'target' => 'bills']],
            'chips' => ['هل أنا رابح؟', 'مشتريات هالشهر'],
            'pdf' => true,
        ];
    }

    // ------------------------------------------------------------------ shop check

    public function health(Carbon $now): array
    {
        $from = $now->copy()->subDays(6)->startOfDay();
        $to = $now->copy()->endOfDay();
        $score = 100;
        $issues = [];
        $good = [];
        $add = function (int $pts, string $text, ?string $target = null) use (&$score, &$issues): void {
            if ($pts > 0) {
                $score -= $pts;
                $issues[] = ['icon' => '⚠️', 'text' => $text, 'tip' => '−'.$pts.' نقطة', 'target' => $target];
            }
        };
        if (Schema::hasTable('cashier_bills')) {
            $bills = DB::table('cashier_bills')->where('store_id', $this->store->id)->where('status', '!=', 'rejected')
                ->whereBetween('created_at', [$from->copy()->utc(), $to->copy()->utc()])->get();
            $noPhoto = $bills->whereNull('photo_path')->count();
            $noQr = $bills->where('qr_read', false)->count();
            $oldPending = $bills->where('status', 'pending')->filter(fn ($b) => Carbon::parse($b->created_at, 'UTC')->lessThan(now()->subDays(3)))->count();
            if ($noPhoto) {
                $add(min(15, $noPhoto * 3), $noPhoto.' فاتورة بدون صورة', 'bills');
            }
            if ($noQr) {
                $add(min(10, $noQr * 2), $noQr.' فاتورة بدون باركود ضريبي', 'bills');
            }
            if ($oldPending) {
                $add(5, $oldPending.' فاتورة معلّقة أكثر من ٣ أيام', 'bills');
            }
            if ($bills->isNotEmpty() && ! $noPhoto) {
                $good[] = 'كل الفواتير مصوّرة';
            }
        }
        $stock = $this->r->stock();
        $low = count($stock['products']) + count($stock['materials']);
        if ($low) {
            $add(min(10, $low * 2), $low.' صنف خلص أو قرب يخلص', 'inventory');
        } elseif ($stock['tracked'] > 0) {
            $good[] = 'المخزون تمام';
        }
        $diffs = 0;
        if (Schema::hasTable('cashier_shifts')) {
            foreach (DB::table('cashier_shifts')->where('store_id', $this->store->id)->whereBetween('closed_at', [$from->copy()->utc(), $to->copy()->utc()])->get(['summary']) as $sh) {
                $d = (float) ((json_decode((string) $sh->summary, true) ?: [])['difference'] ?? 0);
                if (abs($d) >= 5) {
                    $diffs++;
                }
            }
        }
        if ($diffs) {
            $add(min(20, $diffs * 5), $diffs.' وردية فيها فرق كاش', 'staff_sales');
        } else {
            $good[] = 'الورديات مطابقة';
        }
        $active = DB::table('products')->where('store_id', $this->store->id)->whereNull('deleted_at')->where('status', 'active')->count();
        $unsold = count($this->r->unsold($from, $to));
        if ($active >= 5 && $unsold / max(1, $active) > 0.3) {
            $add(10, $unsold.' منتج من '.$active.' ما انباع هالأسبوع', 'products');
        }
        $sum = $this->r->summary($from, $to);
        if ($sum['total'] > 0 && $sum['returns'] / $sum['total'] > 0.05) {
            $add(10, 'المرتجعات '.round($sum['returns'] / $sum['total'] * 100).'٪ من المبيعات', null);
        } elseif ($sum['total'] > 0) {
            $good[] = 'المرتجعات قليلة';
        }
        $score = max(0, $score);

        return [
            'title' => 'محلك '.$score.'/100 هالأسبوع '.($score >= 85 ? '✓' : ($score >= 65 ? '👍' : '⚠️')),
            'progress' => $score,
            'rows' => $good ? array_map(fn ($g) => ['k' => '✓ '.$g, 'v' => ''], $good) : [],
            'tips' => array_map(fn ($i) => ['icon' => $i['icon'], 'text' => $i['text'], 'tip' => $i['tip']], $issues),
            'actions' => collect($issues)->pluck('target')->filter()->unique()->take(3)->map(fn ($t) => ['label' => self::targetLabel($t), 'target' => $t])->values()->all(),
            'note' => $issues === [] ? 'كل شي مرتب هالأسبوع 👏' : 'صلّح النقاط اللي فوق وارفع درجتك الأسبوع الجاي.',
            'chips' => ['هل أنا رابح؟', 'المخزون'],
        ];
    }

    public static function targetLabel(string $t): string
    {
        return ['bills' => 'فواتير المشتريات', 'inventory' => 'المخزون', 'staff_sales' => 'مبيعات الموظفين', 'products' => 'مبيعات المنتجات',
            'supply' => 'التوريد', 'loyalty' => 'بطاقة الولاء', 'tax_file' => 'الملف الضريبي', 'zad_ai_settings' => 'إعدادات زاد AI', 'screens' => 'شاشات المنيو'][$t] ?? $t;
    }

    // ------------------------------------------------------------------ planning

    public function forecast(Carbon $now): array
    {
        $day = $now->copy()->addDay();
        $totals = [];
        $qty = [];
        for ($w = 1; $w <= 4; $w++) {
            $d = $day->copy()->subWeeks($w);
            $s = $this->r->summary($d->copy()->startOfDay(), $d->copy()->endOfDay());
            if ($s['count'] === 0) {
                continue;
            }
            $totals[] = $s['total'];
            foreach ($this->r->productLines($d->copy()->startOfDay(), $d->copy()->endOfDay()) as $l) {
                $qty[$l['name']] = ($qty[$l['name']] ?? 0) + $l['quantity'];
            }
        }
        $name = ZadAiLanguage::dayName($day->dayOfWeek);
        if (count($totals) < 2) {
            return ['title' => 'ما عندي أيام '.$name.' كفاية للتوقع', 'note' => 'أحتاج على الأقل يومين '.$name.' فيها مبيعات من الأسابيع اللي فاتت.', 'chips' => ['مبيعات أمس']];
        }
        $n = count($totals);
        arsort($qty);
        $avg = array_sum($totals) / $n;

        return [
            'title' => 'بكرة '.$name.' '.$day->format('j/n'),
            'rows' => [['k' => 'المتوقع تقريباً', 'v' => self::m(round($avg)), 'hint' => 'من متوسط آخر '.$n.' أيام '.$name],
                ['k' => 'أقل يوم منها', 'v' => self::m(min($totals))], ['k' => 'أعلى يوم منها', 'v' => self::m(max($totals))]],
            'table' => ['title' => 'جهّز تقريباً', 'columns' => ['المنتج', 'الكمية المتوقعة'],
                'rows' => array_map(fn ($k, $v) => [$k, (string) (int) ceil($v / $n)], array_slice(array_keys($qty), 0, 10), array_slice(array_values($qty), 0, 10))],
            'note' => 'جهّز حسب الجدول وزد شوي على الأصناف الأكثر طلباً. التوقع من أرقامك، والمناسبات والطقس تغيّر.',
            'chips' => ['أكثر منتج انباع', 'هدف الشهر'],
            'pdf' => true,
        ];
    }

    public function whyDrop(array $period): array
    {
        $days = (int) $period['from']->diffInDays($period['to']) + 1;
        $shift = $days === 1 ? 7 : $days;
        $pf = $period['from']->copy()->subDays($shift);
        $pt = $period['to']->copy()->subDays($shift);
        $now = $this->r->summary($period['from'], $period['to']);
        $was = $this->r->summary($pf, $pt);
        if ($was['total'] <= 0) {
            return ['title' => 'ما عندي فترة قبلها أقارن فيها', 'note' => 'ما فيه مبيعات في الفترة اللي قبل '.$period['label'].'.', 'chips' => ['مبيعات '.$period['label']]];
        }
        $diff = $now['total'] - $was['total'];
        $vs = $days === 1 ? 'نفس اليوم الأسبوع اللي قبله' : 'الفترة اللي قبلها';
        if ($diff >= 0) {
            return ['title' => 'المبيعات ما نقصت 👍', 'rows' => [['k' => $period['label'], 'v' => self::m($now['total'])], ['k' => $vs, 'v' => self::m($was['total'])]],
                'note' => 'بالعكس، زادت '.self::m($diff).'.', 'chips' => ['أكثر منتج انباع']];
        }
        $a = collect($this->r->productLines($period['from'], $period['to']))->keyBy('name');
        $b = collect($this->r->productLines($pf, $pt))->keyBy('name');
        $changes = $b->map(fn ($x, $name) => ['name' => $name, 'diff' => round(($a[$name]['revenue'] ?? 0) - $x['revenue'], 2), 'pct' => $x['revenue'] > 0 ? round((($a[$name]['revenue'] ?? 0) - $x['revenue']) / $x['revenue'] * 100) : 0])
            ->sortBy('diff')->filter(fn ($x) => $x['diff'] < 0)->take(3)->values();
        $tips = [];
        if ($now['count'] < $was['count']) {
            $tips[] = ['icon' => '🧾', 'text' => 'الطلبات قلّت من '.$was['count'].' إلى '.$now['count'].'.', 'tip' => 'المشكلة في عدد الزبائن: روّج أو سوّ عرض وقت الزحمة.'];
        }
        if ($now['average'] < $was['average'] * 0.92) {
            $tips[] = ['icon' => '💳', 'text' => 'متوسط الطلب نزل من '.self::m($was['average']).' إلى '.self::m($now['average']).'.', 'tip' => 'الكاشير يقترح إضافة (مشروب أو حلا) مع كل طلب.'];
        }
        foreach ($changes as $c) {
            $tips[] = ['icon' => '📉', 'text' => '«'.$c['name'].'» نقص '.self::m(abs($c['diff'])).($c['pct'] ? ' ('.$c['pct'].'٪)' : '').'.', 'tip' => 'تأكد إنه متوفر وجودته ثابتة.'];
        }
        if ($was['peak_hour'] !== null && $now['peak_hour'] !== null && $was['peak_hour'] !== $now['peak_hour']) {
            $tips[] = ['icon' => '⏰', 'text' => 'وقت الزحمة تغيّر من الساعة '.$was['peak_hour'].' إلى '.$now['peak_hour'].'.', 'tip' => 'تأكد إن الكاشير والتجهيز جاهزين بالوقت الجديد.'];
        }

        return [
            'title' => 'المبيعات نقصت '.self::m(abs($diff)).' ('.ZadAiService::pct($now['total'], $was['total']).')',
            'rows' => [['k' => $period['label'], 'v' => self::m($now['total'])], ['k' => $vs, 'v' => self::m($was['total'])]],
            'tips' => $tips,
            'note' => 'هذا من أرقام محلك. المناسبات والطقس والرواتب تأثر بعد.',
            'chips' => ['أكثر منتج انباع', 'وش ما انباع؟'],
        ];
    }

    public function customers(Carbon $now): array
    {
        if (! Schema::hasTable('cashier_loyalty_members')) {
            return ['title' => 'بطاقة الولاء مو مفعّلة', 'note' => 'فعّل بطاقة الولاء عشان أعرف عملاءك الدائمين.', 'actions' => [['label' => 'بطاقة الولاء', 'target' => 'loyalty']]];
        }
        $rows = DB::table('cashier_loyalty_members')->where('store_id', $this->store->id)->where('visits', '>=', 3)
            ->whereNotNull('last_visit_at')->where('last_visit_at', '<', $now->copy()->subDays(21)->utc())
            ->orderByDesc('total_spent')->limit(25)->get();
        $all = DB::table('cashier_loyalty_members')->where('store_id', $this->store->id)->count();
        if ($rows->isEmpty()) {
            return ['title' => $all ? 'ما فيه عميل دائم غايب عنك 👏' : 'ما عندك أعضاء في بطاقة الولاء للحين',
                'note' => $all ? 'كل عملائك الدائمين (٣ زيارات وأكثر) زاروك خلال آخر ٣ أسابيع.' : 'فعّل بطاقة الولاء وخل الكاشير يسجّل جوال العميل.',
                'actions' => [['label' => 'بطاقة الولاء', 'target' => 'loyalty']]];
        }

        return [
            'title' => $rows->count().' عميل دائم غابوا عنك أكثر من ٣ أسابيع',
            'rows' => $rows->take(5)->map(fn ($m) => ['k' => $m->name ?: 'عميل '.substr($m->phone, -4), 'v' => $m->visits.' زيارة',
                'hint' => 'آخر زيارة قبل '.(int) Carbon::parse($m->last_visit_at, 'UTC')->diffInDays($now).' يوم'])->all(),
            'table' => ['title' => 'القائمة', 'columns' => ['العميل', 'الجوال', 'الزيارات', 'صرف', 'آخر زيارة'],
                'rows' => $rows->map(fn ($m) => [$m->name ?: '—', '0'.substr($m->phone, 3), (string) $m->visits, self::m((float) $m->total_spent),
                    Carbon::parse($m->last_visit_at, 'UTC')->setTimezone(ZadAiLanguage::TZ)->format('j/n')])->all()],
            'note' => 'أرسل لهم عرض «اشتقنا لك» بنفسك بالواتساب، مثلاً خصم ١٠٪ على زيارتهم الجاية.',
            'actions' => [['label' => 'بطاقة الولاء', 'target' => 'loyalty']],
            'chips' => ['أكثر منتج انباع'],
            'pdf' => true,
        ];
    }

    public function branches(array $period): array
    {
        $rows = SaleReceipt::query()->where('store_id', $this->store->id)->where('status', 'paid')
            ->whereBetween('issued_at', [$period['from']->copy()->utc(), $period['to']->copy()->utc()])
            ->get(['cashier_device_id', 'total'])->groupBy(fn ($r) => (int) $r->cashier_device_id);
        $names = Schema::hasTable('cashier_devices') ? DB::table('cashier_devices')->where('store_id', $this->store->id)->pluck('name', 'id')->all() : [];
        $list = $rows->map(fn ($g, $id) => ['name' => $id ? ($names[$id] ?? 'جهاز '.$id) : 'حساب المالك / جوال الموظف', 'count' => $g->count(), 'total' => round((float) $g->sum('total'), 2)])
            ->sortByDesc('total')->values()->all();
        if (count($list) < 2) {
            return ['title' => 'عندك جهاز بيع واحد في '.$period['label'], 'rows' => array_map(fn ($x) => ['k' => $x['name'], 'v' => self::m($x['total'])], $list),
                'note' => 'لو عندك فروع، اربط جهاز كاشير لكل فرع وسمّه باسم الفرع، وأقارن بينها.', 'chips' => ['مبيعات '.$period['label']]];
        }

        return [
            'title' => 'مقارنة الفروع والأجهزة '.$period['label'],
            'rows' => array_map(fn ($x) => ['k' => $x['name'], 'v' => self::m($x['total']), 'hint' => $x['count'].' طلب'], $list),
            'note' => 'الأعلى: '.$list[0]['name'].'.',
            'chips' => ['الكاشيرات '.$period['label']],
            'pdf' => true,
        ];
    }

    // ------------------------------------------------------------------ menu

    /** Product cost per unit from its recipe (materials × unit cost), when recorded. */
    private function costs(): array
    {
        if (! Schema::hasTable('cashier_recipe_items') || ! Schema::hasTable('cashier_materials')) {
            return [];
        }

        return DB::table('cashier_recipe_items')->join('cashier_materials', 'cashier_materials.id', '=', 'cashier_recipe_items.material_id')
            ->join('products', 'products.id', '=', 'cashier_recipe_items.product_id')
            ->where('products.store_id', $this->store->id)->where('cashier_materials.store_id', $this->store->id)
            ->groupBy('cashier_recipe_items.product_id')
            ->select('cashier_recipe_items.product_id', DB::raw('SUM(cashier_recipe_items.per_unit * cashier_materials.unit_cost) as cost'))
            ->pluck('cost', 'product_id')->map(fn ($c) => (float) $c)->all();
    }

    public function menu(Carbon $now): array
    {
        $lines = array_values(array_filter($this->r->productLines($now->copy()->subDays(29)->startOfDay(), $now->copy()->endOfDay()), fn ($l) => $l['quantity'] > 0));
        if (count($lines) < 4) {
            return ['title' => 'أحتاج مبيعات أكثر لهندسة المنيو', 'note' => 'أحتاج ٤ منتجات على الأقل انباعت في آخر ٣٠ يوم.', 'chips' => ['أكثر منتج انباع']];
        }
        $costs = $this->costs();
        $withCost = 0;
        foreach ($lines as &$l) {
            $unit = $l['quantity'] ? $l['revenue'] / $l['quantity'] : 0;
            $c = $l['product_id'] ? ($costs[$l['product_id']] ?? null) : null;
            if ($c !== null && $c > 0) {
                $withCost++;
            }
            $l['margin'] = $c !== null && $c > 0 ? $unit - $c : $unit;
        }
        unset($l);
        $q = array_column($lines, 'quantity');
        $mg = array_column($lines, 'margin');
        sort($q);
        sort($mg);
        $medQ = $q[intdiv(count($q), 2)];
        $medM = $mg[intdiv(count($mg), 2)];
        $groups = ['star' => [], 'horse' => [], 'puzzle' => [], 'dog' => []];
        foreach ($lines as $l) {
            $pop = $l['quantity'] >= $medQ;
            $prof = $l['margin'] >= $medM;
            $groups[$pop && $prof ? 'star' : ($pop ? 'horse' : ($prof ? 'puzzle' : 'dog'))][] = $l['name'];
        }
        $label = ['star' => '⭐ نجوم: تنباع كثير و'.($withCost ? 'ربحها' : 'سعرها').' عالي', 'horse' => '🐴 خيول: تنباع كثير و'.($withCost ? 'ربحها' : 'سعرها').' أقل',
            'puzzle' => '🧩 ألغاز: '.($withCost ? 'ربحها' : 'سعرها').' عالي وتنباع قليل', 'dog' => '🪨 ضعيفة: قليلة في الاثنين'];
        $tip = ['star' => 'حافظ عليها وخلها في أول المنيو', 'horse' => 'ارفع سعرها شوي أو قلل تكلفتها', 'puzzle' => 'سوّق لها: صورة أحلى ومكان أبرز', 'dog' => 'فكّر تشيلها أو تغيّرها'];

        return [
            'title' => 'هندسة المنيو (آخر ٣٠ يوم)',
            'tips' => collect($groups)->filter()->map(fn ($names, $k) => ['icon' => '', 'text' => $label[$k].': '.implode('، ', array_slice($names, 0, 6)), 'tip' => $tip[$k]])->values()->all(),
            'table' => ['title' => 'كل المنتجات', 'columns' => ['المنتج', 'الكمية', 'المبلغ', $withCost ? 'ربح الحبة' : 'سعر الحبة'],
                'rows' => array_map(fn ($l) => [$l['name'], (string) $l['quantity'], self::m($l['revenue']), self::m(round($l['margin'], 2))], $lines)],
            'note' => $withCost ? 'الربح من وصفات المنتجات وتكلفة المواد الخام.' : 'ما عندك وصفات بتكلفة، فاستخدمت السعر بدل الربح. سجّل الوصفات من «المخزون» عشان يصير الحساب بالربح الحقيقي.',
            'chips' => ['وش ينطلب مع بعض؟', 'وش ما انباع؟'],
            'pdf' => true,
        ];
    }

    public function pairs(Carbon $now): array
    {
        $receipts = SaleReceipt::query()->where('store_id', $this->store->id)->where('status', 'paid')
            ->whereBetween('issued_at', [$now->copy()->subDays(29)->startOfDay()->utc(), $now->copy()->endOfDay()->utc()])->get(['items']);
        $single = [];
        $pair = [];
        $prices = [];
        foreach ($receipts as $r) {
            $names = [];
            foreach ((array) $r->items as $i) {
                $n = (string) ($i['name'] ?? '');
                if ($n !== '') {
                    $names[$n] = true;
                    $prices[$n] = (float) ($i['unit_price'] ?? 0);
                }
            }
            $names = array_keys($names);
            sort($names);
            foreach ($names as $n) {
                $single[$n] = ($single[$n] ?? 0) + 1;
            }
            for ($a = 0; $a < count($names); $a++) {
                for ($b = $a + 1; $b < count($names); $b++) {
                    $k = $names[$a].'|'.$names[$b];
                    $pair[$k] = ($pair[$k] ?? 0) + 1;
                }
            }
        }
        arsort($pair);
        $top = array_filter($pair, fn ($c) => $c >= 2);
        if ($top === []) {
            return ['title' => 'ما لقيت منتجات تنطلب مع بعض كثير', 'note' => 'أغلب طلباتك منتج واحد، أو المبيعات قليلة. جرّب تقترح إضافة مع كل طلب.', 'chips' => ['أكثر منتج انباع']];
        }
        $rows = [];
        foreach (array_slice($top, 0, 6, true) as $k => $c) {
            [$x, $y] = explode('|', $k);
            $base = ($single[$x] ?? 0) >= ($single[$y] ?? 0) ? $x : $y;
            $other = $base === $x ? $y : $x;
            $rows[] = ['a' => $base, 'b' => $other, 'n' => $c, 'pct' => (int) round($c / max(1, $single[$base]) * 100)];
        }
        $best = $rows[0];
        $combo = round((($prices[$best['a']] ?? 0) + ($prices[$best['b']] ?? 0)) * 0.9);

        return [
            'title' => 'وش ينطلب مع بعض (آخر ٣٠ يوم)',
            'rows' => array_map(fn ($p) => ['k' => $p['a'].' + '.$p['b'], 'v' => $p['n'].' مرة', 'hint' => $p['pct'].'٪ من طلبات '.$p['a']], $rows),
            'note' => $best['pct'].'٪ من اللي يطلبون «'.$best['a'].'» ياخذون «'.$best['b'].'»'.($combo > 0 ? '. سوّ كومبو بـ '.self::m($combo).' (خصم ١٠٪) وخل الكاشير يقترحه.' : '.'),
            'chips' => ['هندسة المنيو', 'أكثر منتج انباع'],
        ];
    }

    public function pricing(string $clean, ?object $product, Carbon $now): array
    {
        if (! $product) {
            return ['title' => 'أي منتج تبي تغيّر سعره؟', 'note' => 'اكتب مثلاً: لو رفعت كبسة الدجاج ريالين، كم يزيد ربحي؟', 'chips' => ['أكثر منتج انباع']];
        }
        $amount = 0.0;
        if (preg_match('/(\d+(?:\.\d+)?)\s*(?:ريال|ر س|رس|sar)?/u', $clean, $m)) {
            $amount = (float) $m[1];
        } elseif (preg_match('/ريالين/u', $clean)) {
            $amount = 2;
        } elseif (preg_match('/(نص ريال|نصف ريال)/u', $clean)) {
            $amount = 0.5;
        } elseif (preg_match('/ريال/u', $clean)) {
            $amount = 1;
        }
        $down = (bool) preg_match('/(نزلت|انزل|خفضت|اخفض|قللت|نقصت|انقص)/u', $clean);
        $delta = $down ? -$amount : $amount;
        if ($amount <= 0) {
            return ['title' => 'كم ريال تبي تغيّر؟', 'note' => 'اكتب مثلاً: لو رفعت «'.$product->name_ar.'» ريالين.', 'chips' => []];
        }
        $qty = $this->r->soldMap($now->copy()->subDays(29)->startOfDay(), $now->copy()->endOfDay())[$product->id] ?? 0;
        $price = (float) $product->price;
        $new = max(0, $price + $delta);
        $impact = round($qty * $delta, 2);
        $breakEven = $down && $new > 0 ? (int) ceil($qty * $price / $new) : null;

        return [
            'title' => 'لو '.($down ? 'نزّلت' : 'رفعت').' «'.$product->name_ar.'» '.self::m($amount),
            'rows' => [
                ['k' => 'السعر الحالي', 'v' => self::m($price)],
                ['k' => 'السعر الجديد', 'v' => self::m($new)],
                ['k' => 'انباع آخر ٣٠ يوم', 'v' => $qty.' مرة'],
                ['k' => $impact >= 0 ? 'يزيد دخلك الشهري تقريباً' : 'ينقص دخلك الشهري تقريباً', 'v' => self::m(abs($impact)), 'hint' => 'لو الكمية بقت نفسها'],
            ],
            'note' => $down ? 'عشان يبقى دخلك نفسه، تحتاج تبيع تقريباً '.$breakEven.' مرة بالشهر بدل '.$qty.'.'
                : 'لو الزيادة بسيطة مقارنة بسعره، غالباً الناس ما تحس. جرّبها أسبوعين واسألني «كم انباع '.$product->name_ar.'».',
            'chips' => ['هندسة المنيو', 'أكثر منتج انباع'],
        ];
    }

    public function status(Carbon $now): array
    {
        $today = $this->r->summary($now->copy()->startOfDay(), $now->copy()->endOfDay());
        $last = $now->copy()->subWeek();
        $lastSame = $this->r->summary($last->copy()->startOfDay(), $last->copy());
        $change = ZadAiService::pct($today['total'], $lastSame['total']);
        $health = $this->health($now);
        $first = $health['tips'][0]['text'] ?? null;
        $line = 'اليوم لين الحين '.self::m($today['total']).' من '.$today['count'].' طلب'.($change ? ' ('.$change.' عن نفس الوقت الأسبوع اللي فات)' : '').'.';

        return [
            'title' => $line,
            'rows' => [['k' => 'فحص المحل هالأسبوع', 'v' => ($health['progress'] ?? 100).'/100']],
            'note' => $first ? 'أهم شي يحتاج انتباهك: '.$first.'.' : 'ما فيه شي يقلق، كل شي ماشي ✓',
            'actions' => $health['actions'] ?? [],
            'chips' => ['مبيعات اليوم', 'فحص المحل', 'هل أنا رابح؟'],
        ];
    }

    public function alerts(): array
    {
        $a = ZadAiWatch::recent((int) $this->store->id, 7);
        if ($a === []) {
            return ['title' => 'ما فيه تنبيهات هالأسبوع 👌', 'note' => 'أنبهك على جوالك أول ما يقفل كاشير ورديته، أو تنسجل فاتورة بدون صورة، أو تكثر المرتجعات أو الخصومات.', 'chips' => ['فحص المحل']];
        }

        return [
            'title' => 'عين المالك: '.count($a).' تنبيه هالأسبوع',
            'rows' => array_map(fn ($x) => ['k' => $x['title'], 'v' => $x['at'], 'hint' => $x['body']], array_slice($a, 0, 10)),
            'chips' => ['الكاشيرات اليوم', 'مشتريات اليوم'],
        ];
    }
}
