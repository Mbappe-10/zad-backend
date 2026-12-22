<?php

namespace App\Services\App\ZadAi;

use App\Services\App\CashierContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * «زاد AI» — the cashier owner's assistant. Reads the question (ZadAiLanguage), pulls the numbers
 * from the store's own records only (ZadAiReports, scoped to $ctx->store->id), and answers in plain
 * Gulf Arabic with a table the app can turn into a PDF. No outside AI, no cost per question.
 *
 * The chat is kept 24 hours, then deleted (ZadAiService::purge, hourly). Sales, bills and
 * receipts are never touched: only the questions and answers in zad_ai_messages.
 */
final class ZadAiService
{
    public const KEEP_HOURS = 24;

    public const CHIPS = ['وش وضعي؟', 'مبيعات اليوم', 'أكثر منتج انباع', 'وش ما انباع اليوم؟', 'هل أنا رابح؟', 'وش أجهّز بكرة؟', 'فحص المحل',
        'الكاشيرات اليوم', 'مشتريات اليوم', 'المخزون', 'طمّني على الضريبة', 'وش ينطلب مع بعض؟', 'عين المالك', 'تقرير الشهر'];

    public static function allowed(CashierContext $ctx): bool
    {
        return $ctx->device === null && $ctx->can('reports');
    }

    public static function money(float $v): string
    {
        $s = number_format($v, 2, '.', ',');
        $s = str_ends_with($s, '.00') ? substr($s, 0, -3) : rtrim(rtrim($s, '0'), '.');

        return $s.' ر.س';
    }

    public static function pct(float $now, float $before): ?string
    {
        if ($before <= 0) {
            return null;
        }
        $p = round(($now - $before) / $before * 100);

        return $p === 0.0 ? 'نفس المستوى' : (($p > 0 ? '↑ ' : '↓ ').abs((int) $p).'٪');
    }

    // ------------------------------------------------------------------ chat

    public function history(CashierContext $ctx): array
    {
        return DB::table('zad_ai_messages')->where('store_id', $ctx->store->id)->where('staff_key', self::staffKey($ctx))
            ->where('created_at', '>=', now()->subHours(self::KEEP_HOURS))->orderBy('id')->limit(80)->get()
            ->map(fn ($m) => [
                'id' => (int) $m->id,
                'role' => $m->role,
                'text' => $m->body,
                'answer' => $m->answer ? json_decode($m->answer, true) : null,
                'at' => Carbon::parse($m->created_at, 'UTC')->toIso8601String(),
                'expires_at' => Carbon::parse($m->created_at, 'UTC')->addHours(self::KEEP_HOURS)->toIso8601String(),
            ])->all();
    }

    public function clear(CashierContext $ctx): int
    {
        return DB::table('zad_ai_messages')->where('store_id', $ctx->store->id)->where('staff_key', self::staffKey($ctx))->delete();
    }

    public static function purge(): int
    {
        return DB::table('zad_ai_messages')->where('created_at', '<', now()->subHours(self::KEEP_HOURS))->delete();
    }

    public function ask(CashierContext $ctx, string $text, ?Carbon $now = null): array
    {
        $now ??= now();
        $answer = $this->answer($ctx, $text, $now);
        $key = self::staffKey($ctx);
        DB::table('zad_ai_messages')->insert([
            ['store_id' => $ctx->store->id, 'staff_key' => $key, 'role' => 'user', 'body' => mb_substr($text, 0, 500), 'answer' => null, 'created_at' => $now->copy()->utc(), 'updated_at' => $now->copy()->utc()],
            ['store_id' => $ctx->store->id, 'staff_key' => $key, 'role' => 'assistant', 'body' => $answer['title'] ?? '', 'answer' => json_encode($answer, JSON_UNESCAPED_UNICODE), 'created_at' => $now->copy()->utc(), 'updated_at' => $now->copy()->utc()],
        ]);

        return $answer;
    }

    private static function staffKey(CashierContext $ctx): string
    {
        return $ctx->staff && ! $ctx->staff->isOwner() ? 's'.$ctx->staff->id : 'owner';
    }

    /** The answer, without saving it (tests and the chat both use this). */
    public function answer(CashierContext $ctx, string $text, ?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy()->setTimezone(ZadAiLanguage::TZ);
        $c = ZadAiLanguage::courtesy($text);
        $clean = $c['clean'];
        $intent = ZadAiLanguage::intent($clean);
        $period = ZadAiLanguage::period($clean, $now);
        $reports = new ZadAiReports((int) $ctx->store->id);

        // «ليش …» about a product, or a library dish named with «أضيف / رايك».
        $isWhy = (bool) preg_match('/(^| )(ليش|ليه|لماذا|لمه|وش السبب|ايش السبب)( |$)/u', $clean);
        $product = $this->productNamed($reports, $clean);
        if ($isWhy && ($product || in_array($intent, ['unsold', 'top', null], true))) {
            $intent = 'why_unsold';
        }
        if ($intent === null && ZadAiFoodLibrary::find($clean) && ! $product) {
            $intent = 'food_advice';
        }
        if ($intent === 'food_advice' && $product && ! ZadAiFoodLibrary::find($clean)) {
            $intent = 'why_unsold';
        }

        // «كم يكلفني كوب الثلج؟»، «كم ربحي في الكركديه بعد خصم 17%؟»
        $costAsked = (bool) preg_match('/(^| )(ال|و|ب)?(ي|ت)?كلف/u', $clean);
        $costProduct = $costAsked || in_array($intent, ['profit', null], true) ? ($product ?? $this->productNamed($reports, $clean, true)) : null;
        if ($intent !== 'waste' && ($costAsked || $costProduct && ($intent === 'profit' || preg_match('/(^| )(ال|ب)?خصم/u', $clean)))) {
            $intent = 'product_cost';
        }

        // Follow-up: «وأمس؟» repeats the last question for the new days.
        if ($intent === null && $period !== null) {
            $intent = $this->lastIntent($ctx);
        }

        $greeting = self::greeting($c);
        if ($intent === null) {
            if ($clean === '' || ($c['salam'] || $c['hello'] || $c['afia'] || $c['thanks']) && mb_strlen($clean) < 4) {
                return self::wrap([
                    'intent' => 'greeting', 'greeting' => $greeting ?? 'هلا والله 🌹',
                    'title' => $c['thanks'] && ! $c['salam'] ? 'العفو، حاضرين دايماً' : 'وش تبي أطلع لك؟',
                    'note' => 'اسألني بلهجتك عن مبيعاتك، أكثر شي انباع، اللي ما انباع، الكاشيرات، المشتريات أو المخزون.',
                    'chips' => self::CHIPS,
                ]);
            }

            return self::wrap([
                'intent' => 'unknown', 'greeting' => $greeting,
                'title' => 'ما فهمت عليك تماماً، تقصد…؟',
                'note' => 'أقدر أجاوبك من أرقام محلك عن: المبيعات، الأكثر مبيعاً، اللي ما انباع، الكاشيرات، المشتريات والمصروفات، المخزون، المرتجعات. وأقدر أنصحك لو تفكر تضيف صنف.',
                'chips' => self::CHIPS,
            ]);
        }

        $period ??= ZadAiLanguage::defaultPeriod($intent, $now);
        $insights = new ZadAiInsights($ctx->store);
        $out = match ($intent) {
            'why_drop' => $insights->whyDrop($period),
            'pricing' => $insights->pricing($clean, $product, $now),
            'alerts' => $insights->alerts(),
            'health' => $insights->health($now),
            'profit' => $insights->profit($now),
            'waste' => $this->waste($ctx, $period),
            'product_cost' => $insights->productCost($costProduct ? (int) $costProduct->id : null, $clean),
            'goal' => $insights->goal($now),
            'tax' => $insights->tax($now),
            'forecast' => $insights->forecast($now),
            'pairs' => $insights->pairs($now),
            'menu' => $insights->menu($now),
            'customers' => $insights->customers($now),
            'branches' => $insights->branches($period),
            'status' => $insights->status($now),
            'summary' => $this->summary($reports, $period),
            'top' => $this->top($reports, $period),
            'unsold' => $this->unsold($reports, $period),
            'staff' => $this->staff($reports, $period),
            'purchases' => $this->bills($reports, 'purchase', $period),
            'expenses' => $this->withRecorded($ctx, $this->bills($reports, 'expense', $period), $period),
            'stock' => $this->stock($reports),
            'returns' => $this->returnsAnswer($reports, $period),
            'why_unsold' => $this->why($reports, $product, $clean, $now),
            'food_advice' => $this->advice($reports, $clean, $now),
            default => $this->help(),
        };

        return self::wrap(['intent' => $intent, 'greeting' => $greeting, 'period' => [
            'key' => $period['key'], 'label' => $period['label'], 'from' => $period['from']->toDateString(), 'to' => $period['to']->toDateString(),
        ]] + $out);
    }

    private static function greeting(array $c): ?string
    {
        $parts = [];
        if ($c['salam']) {
            $parts[] = 'وعليكم السلام ورحمة الله';
        } elseif ($c['hello']) {
            $parts[] = 'هلا والله';
        }
        if ($c['afia']) {
            $parts[] = 'الله يعافيك';
        } elseif ($c['thanks']) {
            $parts[] = 'العفو';
        }

        return $parts ? implode('، ', $parts).' 🌹' : null;
    }

    private static function wrap(array $a): array
    {
        return $a + ['greeting' => null, 'rows' => [], 'table' => null, 'note' => null, 'tips' => [], 'chips' => [], 'pdf' => false, 'actions' => [], 'progress' => null];
    }

    private function lastIntent(CashierContext $ctx): ?string
    {
        $last = DB::table('zad_ai_messages')->where('store_id', $ctx->store->id)->where('staff_key', self::staffKey($ctx))
            ->where('role', 'assistant')->where('created_at', '>=', now()->subHours(self::KEEP_HOURS))->orderByDesc('id')->value('answer');
        $intent = $last ? (json_decode($last, true)['intent'] ?? null) : null;

        return in_array($intent, ['summary', 'top', 'unsold', 'staff', 'purchases', 'expenses', 'returns', 'branches', 'why_drop'], true) ? $intent : null;
    }

    private function productNamed(ZadAiReports $reports, string $clean, bool $loose = false): ?object
    {
        // Loose: «كوب الثلج» is the product «كوب ثلج».
        $plain = fn (string $x) => $loose ? preg_replace('/(^| )ال(?=\p{L}{2})/u', '$1', $x) : $x;
        $t = ' '.$plain($clean).' ';
        $best = null;
        $len = 0;
        foreach ($reports->products() as $p) {
            $n = $plain(ZadAiLanguage::normalize((string) $p->name_ar));
            if (mb_strlen($n) >= 3 && str_contains($t, ' '.$n) && mb_strlen($n) > $len) {
                $best = $p;
                $len = mb_strlen($n);
            }
        }

        return $best;
    }

    /** Same days one week earlier for a single day, else the same length just before. */
    private static function previous(array $period): array
    {
        $days = (int) $period['from']->diffInDays($period['to']) + 1;
        $shift = $days === 1 ? 7 : $days;

        return ['from' => $period['from']->copy()->subDays($shift), 'to' => $period['to']->copy()->subDays($shift)];
    }

    // ------------------------------------------------------------------ answers

    private function summary(ZadAiReports $r, array $period): array
    {
        $s = $r->summary($period['from'], $period['to']);
        $prev = self::previous($period);
        $p = $r->summary($prev['from'], $prev['to']);
        $change = self::pct($s['total'], $p['total']);
        $top = array_slice($r->productLines($period['from'], $period['to']), 0, 5);
        $vs = ((int) $period['from']->diffInDays($period['to']) === 0) ? 'نفس اليوم الأسبوع اللي فات' : 'الفترة اللي قبلها';

        $rows = [
            ['k' => 'إجمالي المبيعات', 'v' => self::money($s['total']), 'hint' => $change ? $change.' عن '.$vs : null],
            ['k' => 'عدد الطلبات', 'v' => (string) $s['count']],
            ['k' => 'متوسط الطلب', 'v' => self::money($s['average'])],
            ['k' => 'كاش', 'v' => self::money($s['cash'])],
            ['k' => 'شبكة', 'v' => self::money($s['network'])],
        ];
        if ($s['other'] > 0) {
            $rows[] = ['k' => 'طرق أخرى', 'v' => self::money($s['other'])];
        }
        if ($s['online'] > 0) {
            $rows[] = ['k' => 'منها أونلاين', 'v' => self::money($s['online'])];
        }
        if ($s['discounts'] > 0) {
            $rows[] = ['k' => 'الخصومات', 'v' => self::money($s['discounts'])];
        }
        if ($s['returns'] > 0) {
            $rows[] = ['k' => 'المرتجعات ('.$s['returns_count'].')', 'v' => self::money($s['returns'])];
            $rows[] = ['k' => 'الصافي بعد المرتجعات', 'v' => self::money($s['net'])];
        }

        $note = $s['count'] === 0 ? 'ما فيه مبيعات مسجلة في هذي الفترة.'
            : ($s['peak_hour'] !== null ? 'أزحم ساعة: '.self::hourLabel($s['peak_hour']).' ('.$s['peak_hour_count'].' طلب).' : null);

        return [
            'title' => 'مبيعات '.$period['label'],
            'rows' => $rows,
            'table' => $top ? ['title' => 'أكثر المنتجات', 'columns' => ['المنتج', 'الكمية', 'المبلغ'],
                'rows' => array_map(fn ($l) => [$l['name'], (string) $l['quantity'], self::money($l['revenue'])], $top)] : null,
            'note' => $note,
            'source' => 'من '.$s['count'].' فاتورة مدفوعة في سجل محلك.',
            'receipts' => ['from' => $period['from']->toDateString(), 'to' => $period['to']->toDateString(), 'count' => $s['count']],
            'chips' => ['أكثر منتج انباع', 'وش ما انباع؟', 'الكاشيرات'],
            'pdf' => true,
        ];
    }

    private function top(ZadAiReports $r, array $period): array
    {
        $lines = $r->productLines($period['from'], $period['to']);
        $total = array_sum(array_column($lines, 'revenue')) ?: 1;
        $top = array_slice($lines, 0, 10);
        if ($top === []) {
            return ['title' => 'ما فيه مبيعات '.$period['label'], 'note' => 'أول ما تبيع، أقولك وش الأكثر طلباً.', 'chips' => ['مبيعات أمس', 'تقرير الشهر']];
        }
        $first = $top[0];

        return [
            'title' => 'أكثر المنتجات مبيعاً '.$period['label'],
            'rows' => array_map(fn ($l, $i) => ['k' => ($i + 1).'. '.$l['name'], 'v' => $l['quantity'].' مرة', 'hint' => self::money($l['revenue'])], array_slice($top, 0, 5), array_keys(array_slice($top, 0, 5))),
            'table' => ['title' => 'الترتيب كامل', 'columns' => ['المنتج', 'الكمية', 'المبلغ', 'النسبة'],
                'rows' => array_map(fn ($l) => [$l['name'], (string) $l['quantity'], self::money($l['revenue']), round($l['revenue'] / $total * 100).'٪'], $top)],
            'note' => '«'.$first['name'].'» = '.round($first['revenue'] / $total * 100).'٪ من مبيعات '.$period['label'].'. خله دايماً متوفر.',
            'chips' => ['وش ما انباع؟', 'مبيعات '.$period['label']],
            'pdf' => true,
        ];
    }

    private function unsold(ZadAiReports $r, array $period): array
    {
        $items = $r->unsold($period['from'], $period['to']);
        if ($items === []) {
            return ['title' => 'كل منتجاتك انباعت '.$period['label'].' 👏', 'note' => 'ما فيه منتج نشط بدون مبيعات في هذي الفترة.', 'chips' => ['أكثر منتج انباع']];
        }
        $rows = array_map(fn ($p) => ['k' => $p['name'], 'v' => $p['days_since'] !== null ? 'آخر بيعة قبل '.$p['days_since'].' يوم' : ($p['new'] ? 'منتج جديد' : 'ما انباع من ٤ شهور+')], array_slice($items, 0, 8));
        $worst = $items[0];

        return [
            'title' => 'منتجات ما انباعت '.$period['label'].' ('.count($items).')',
            'rows' => $rows,
            'table' => ['title' => 'القائمة', 'columns' => ['المنتج', 'السعر', 'آخر بيعة'],
                'rows' => array_map(fn ($p) => [$p['name'], self::money($p['price']), $p['days_since'] !== null ? 'قبل '.$p['days_since'].' يوم' : '—'], $items)],
            'note' => 'تبي أحلل لك ليش «'.$worst['name'].'» ما ينباع؟',
            'actions' => [['label' => 'اعرض «'.$worst['name'].'» عرض اليوم بخصم ٢٠٪', 'target' => 'offer', 'product_id' => $worst['product_id'], 'percent' => 20],
                ['label' => 'شاشات المنيو', 'target' => 'screens'], ['label' => 'مبيعات المنتجات', 'target' => 'products']],
            'chips' => ['ليش ما انباع '.$worst['name'], 'أكثر منتج انباع'],
            'pdf' => true,
        ];
    }

    private function staff(ZadAiReports $r, array $period): array
    {
        $rows = $r->staff($period['from'], $period['to']);
        if ($rows === []) {
            return ['title' => 'ما فيه مبيعات كاشير '.$period['label'], 'chips' => ['مبيعات أمس']];
        }
        $diff = array_filter($rows, fn ($x) => abs($x['cash_difference']) >= 1);

        return [
            'title' => 'مبيعات الكاشيرات '.$period['label'],
            'rows' => array_map(fn ($x) => ['k' => $x['name'], 'v' => $x['count'].' طلب · '.self::money($x['total']),
                'hint' => $x['discounts'] > 0 ? 'خصومات '.self::money($x['discounts']) : null], $rows),
            'table' => ['title' => 'التفاصيل', 'columns' => ['الكاشير', 'الطلبات', 'المبيعات', 'الخصومات', 'فرق الكاش'],
                'rows' => array_map(fn ($x) => [$x['name'], (string) $x['count'], self::money($x['total']), self::money($x['discounts']), self::money($x['cash_difference'])], $rows)],
            'note' => $diff ? 'انتبه: فيه فرق كاش عند '.implode('، ', array_map(fn ($x) => $x['name'].' ('.self::money($x['cash_difference']).')', $diff)).'.'
                : 'الأعلى مبيعاً: '.$rows[0]['name'].'.',
            'chips' => ['مبيعات '.$period['label'], 'المرتجعات '.$period['label']],
            'pdf' => true,
        ];
    }

    /** Expenses typed into the cashier (rent, gas, power…), next to the photographed bills. */
    private function withRecorded(CashierContext $ctx, array $answer, array $period): array
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('cashier_expenses')) {
            return $answer;
        }
        $month = $period['from']->format('Y-m');
        $e = app(\App\Services\App\CashierGrowthService::class)->expenses($ctx->store, $month);
        if ($e['total'] > 0) {
            $answer['rows'][] = ['k' => 'المصاريف المسجّلة يدوياً لشهر '.$month, 'v' => self::money($e['total'])];
            foreach ($e['by_category'] as $c) {
                $answer['rows'][] = ['k' => '— '.$c['label'], 'v' => self::money($c['total'])];
            }
        }

        return $answer;
    }

    /** Batch waste, for the owner only. */
    private function waste(CashierContext $ctx, array $period): array
    {
        $service = app(\App\Services\App\CashierWasteService::class);
        if (! $ctx->isOwner()) {
            return ['title' => 'تقرير الهدر لمالك المحل فقط.'];
        }
        if (! $service->ready()) {
            return ['title' => 'تقرير الهدر لسه ما تفعّل.'];
        }
        $month = $period['from']->format('Y-m');
        $w = $service->report($ctx->store, $month);
        $tips = [];
        if ($w['by_staff'] !== [] && $w['by_staff'][0]['waste_cost'] > 0) {
            $tips[] = ['icon' => '👀', 'text' => 'أعلى هدر مسجّل عند '.$w['by_staff'][0]['name'].'.', 'tip' => 'راجع معه طريقة التحضير قبل ما تحكم.'];
        }

        return [
            'title' => $w['batches'] === 0 ? 'ما فيه دفعات إنتاج مسجّلة لشهر '.$month : 'هدر شهر '.$month.': '.self::money($w['waste_cost']),
            'rows' => $w['batches'] === 0 ? [] : [
                ['k' => 'دفعات الإنتاج', 'v' => (string) $w['batches']],
                ['k' => 'المفروض يطلع', 'v' => (string) $w['expected_quantity']],
                ['k' => 'الناقص (هدر)', 'v' => $w['waste_quantity'].' ('.$w['waste_percent'].'٪)'],
                ['k' => 'تكلفة الهدر', 'v' => self::money($w['waste_cost'])],
            ],
            'table' => $w['by_staff'] === [] ? null : ['title' => 'حسب الموظف', 'columns' => ['الموظف', 'الدفعات', 'الهدر', 'تكلفته'],
                'rows' => array_map(fn ($s) => [$s['name'], (string) $s['batches'], (string) $s['waste_quantity'], self::money($s['waste_cost'])], $w['by_staff'])],
            'tips' => $tips,
            'note' => 'الهدر يُحسب من الدفعات اللي سجّلت فيها «المفروض» و«طلع فعلاً».',
            'chips' => ['هل أنا رابح؟', 'مصاريف هالشهر'],
        ];
    }

    private function bills(ZadAiReports $r, string $kind, array $period): array
    {
        $b = $r->bills($kind, $period['from'], $period['to']);
        $label = $kind === 'purchase' ? 'المشتريات' : 'المصروفات';
        $rows = [
            ['k' => 'الإجمالي', 'v' => self::money($b['total'])],
            ['k' => 'عدد الفواتير', 'v' => (string) $b['count']],
            ['k' => 'منها ضريبة', 'v' => self::money($b['vat'])],
        ];
        foreach ($b['by'] as $who => $sum) {
            $rows[] = ['k' => 'سجّلها '.$who, 'v' => self::money($sum)];
        }
        if ($kind === 'purchase') {
            $s = $r->supplyReceived($period['from'], $period['to']);
            if ($s['count'] > 0) {
                $rows[] = ['k' => 'توريد مستلم من الموردين ('.$s['count'].')', 'v' => self::money($s['total'])];
            }
        }
        $warn = [];
        if ($b['pending'] > 0) {
            $warn[] = $b['pending'].' فاتورة تنتظر اعتمادك';
        }
        if ($b['no_qr'] > 0) {
            $warn[] = $b['no_qr'].' فاتورة بدون باركود ضريبي مقروء';
        }
        if ($b['gallery'] > 0) {
            $warn[] = $b['gallery'].' فاتورة مرفوعة من الألبوم مو من الكاميرا';
        }

        return [
            'title' => $label.' '.$period['label'],
            'rows' => $rows,
            'table' => $b['items'] ? ['title' => 'الفواتير', 'columns' => ['الوقت', 'المورد', 'البند', 'المبلغ', 'سجّلها', 'الحالة'],
                'rows' => array_map(fn ($x) => [$x['at'], $x['supplier'], $x['category'], self::money($x['total']), $x['by'],
                    ['pending' => 'بانتظار الاعتماد', 'approved' => 'معتمدة'][$x['status']] ?? $x['status']], $b['items'])] : null,
            'note' => $b['count'] === 0 ? 'ما فيه فواتير '.$label.' مسجلة في هذي الفترة.' : ($warn ? 'انتبه: '.implode('، ', $warn).'.' : 'كل الفواتير معها صورة وباركود ✓'),
            'source' => 'من فواتير '.$label.' المصوّرة في محلك (المرفوضة ما تنحسب).',
            'actions' => [['label' => 'فواتير المشتريات', 'target' => 'bills']],
            'chips' => [$kind === 'purchase' ? 'مصروفات '.$period['label'] : 'مشتريات '.$period['label'], 'مبيعات '.$period['label']],
            'pdf' => true,
        ];
    }

    private function stock(ZadAiReports $r): array
    {
        $s = $r->stock();
        $all = array_merge(
            array_map(fn ($p) => [$p['name'], (string) $p['quantity'], $p['quantity'] <= 0 ? 'خلص' : 'قرب يخلص', 'منتج'], $s['products']),
            array_map(fn ($m) => [$m['name'], rtrim(rtrim(number_format($m['quantity'], 3, '.', ''), '0'), '.').' '.$m['unit'], 'تحت حد التنبيه', 'مادة خام'], $s['materials']),
        );
        if ($all === []) {
            return [
                'title' => 'المخزون تمام ✓',
                'note' => $s['tracked'] === 0 ? 'ما فيه منتجات مفعّل لها تتبع المخزون. فعّله من «المخزون» عشان أنبهك قبل ما يخلص شي.' : 'ما فيه منتج أو مادة قربت تخلص.',
                'chips' => ['مشتريات اليوم'],
            ];
        }

        return [
            'title' => 'المخزون: '.count($all).' صنف يحتاج انتباه',
            'rows' => array_map(fn ($x) => ['k' => $x[0], 'v' => $x[1], 'hint' => $x[2]], array_slice($all, 0, 8)),
            'table' => ['title' => 'القائمة', 'columns' => ['الصنف', 'الباقي', 'الحالة', 'النوع'], 'rows' => $all],
            'note' => 'اطلبها من المورد قبل الزحمة.',
            'actions' => [['label' => 'أضفها لطلب التوريد', 'target' => 'supply'], ['label' => 'المخزون', 'target' => 'inventory']],
            'chips' => ['مشتريات هالأسبوع', 'أكثر منتج انباع'],
            'pdf' => true,
        ];
    }

    private function returnsAnswer(ZadAiReports $r, array $period): array
    {
        $x = $r->returns($period['from'], $period['to']);

        return [
            'title' => 'المرتجعات '.$period['label'],
            'rows' => [['k' => 'عددها', 'v' => (string) $x['count']], ['k' => 'مبلغها', 'v' => self::money($x['total'])]],
            'table' => $x['items'] ? ['title' => 'التفاصيل', 'columns' => ['الوقت', 'المبلغ', 'السبب', 'بواسطة'],
                'rows' => array_map(fn ($i) => [$i['at'], self::money($i['total']), $i['reason'], $i['by']], $x['items'])] : null,
            'note' => $x['count'] === 0 ? 'ما فيه مرتجعات 👌' : null,
            'chips' => ['الكاشيرات '.$period['label']],
            'pdf' => $x['count'] > 0,
        ];
    }

    private function why(ZadAiReports $r, ?object $p, string $clean, Carbon $now): array
    {
        if (! $p) {
            $items = $r->unsold($now->copy()->subDays(13)->startOfDay(), $now->copy()->endOfDay());

            return [
                'title' => 'أي منتج تقصد؟',
                'note' => 'اكتب اسم المنتج، مثلاً: ليش ما انباع '.($items[0]['name'] ?? 'المنتج').'؟',
                'chips' => array_map(fn ($i) => 'ليش ما انباع '.$i['name'], array_slice($items, 0, 4)),
            ];
        }
        $d30 = $now->copy()->subDays(29)->startOfDay();
        $sold30 = $r->soldMap($d30, $now->copy()->endOfDay())[$p->id] ?? 0;
        $sold60 = $r->soldMap($now->copy()->subDays(59)->startOfDay(), $d30->copy()->subSecond())[$p->id] ?? 0;
        $last = $r->lastSold([$p->id])[$p->id] ?? null;
        $days = $last ? (int) Carbon::parse($last)->diffInDays($now) : null;
        $all = $r->products();
        $tips = [];

        if ($p->status !== 'active') {
            $tips[] = ['icon' => '⛔', 'text' => 'المنتج موقوف أو مخفي، فما يطلع للعملاء أصلاً.', 'tip' => 'فعّله من «المنتجات» لو تبيه ينباع.'];
        }
        if ($p->track_stock && (int) $p->stock_quantity <= 0) {
            $tips[] = ['icon' => '📦', 'text' => 'مخزونه خالص (صفر)، فالكاشير والطلب الذاتي ما يقدرون يبيعونه.', 'tip' => 'حدّث الكمية من «المخزون».'];
        }
        $peers = $all->where('category_id', $p->category_id)->where('id', '!=', $p->id)->where('status', 'active')->filter(fn ($x) => (float) $x->price > 0);
        if ($peers->count() >= 2 && (float) $p->price > 0) {
            $avg = (float) $peers->avg('price');
            if ((float) $p->price >= $avg * 1.4) {
                $tips[] = ['icon' => '💰', 'text' => 'سعره '.self::money((float) $p->price).'، أغلى من متوسط نفس القسم عندك ('.self::money($avg).') بـ '.round(((float) $p->price / $avg - 1) * 100).'٪.',
                    'tip' => 'جرّب سعر أقرب لـ '.self::money(round($avg * 1.15)).'، أو خلّه في كومبو مع منتج ينباع.'];
            }
        }
        if (empty($p->images)) {
            $tips[] = ['icon' => '📷', 'text' => 'ما له صورة، والعميل غالباً يختار اللي يشوفه.', 'tip' => 'صوّره اليوم بخلفية سادة وإضاءة جانبية.'];
        }
        if ($p->created_at && $p->created_at->greaterThan($now->copy()->subDays(10))) {
            $tips[] = ['icon' => '🆕', 'text' => 'منتج جديد (انضاف قبل '.(int) $p->created_at->diffInDays($now).' يوم)، والناس لسه ما تعرفه.', 'tip' => 'حطه في شاشة المنيو، وخل الكاشير يقترحه.'];
        }
        if ($sold60 >= 4 && $sold30 <= $sold60 * 0.5) {
            $line = ['icon' => '📉', 'text' => 'كان ينباع '.$sold60.' مرة في الشهر اللي قبل، ونزل لـ '.$sold30.' هالشهر.', 'tip' => 'راجع الطعم والكمية، أو سوّ عليه عرض أسبوع.'];
            $rival = $all->where('category_id', $p->category_id)->where('id', '!=', $p->id)
                ->filter(fn ($x) => $x->created_at && $x->created_at->greaterThan($now->copy()->subDays(45)))->first();
            if ($rival) {
                $line['text'] .= ' ونزوله بدأ تقريباً من يوم ما انضاف «'.$rival->name_ar.'» في نفس القسم، ممكن الناس صارت تختاره بداله.';
            }
            $tips[] = $line;
        }
        $food = ZadAiFoodLibrary::find(ZadAiLanguage::normalize((string) $p->name_ar));
        if ($food && ! ZadAiFoodLibrary::inSeason($food['seasons'], $now)) {
            $tips[] = ['icon' => '🗓️', 'text' => $food['label'].' موسمه '.ZadAiFoodLibrary::seasonLabels($food['seasons']).'، فطبيعي يخف الحين.', 'tip' => 'رجّعه للواجهة في موسمه.'];
        }
        if ($food) {
            [$h1, $h2] = ZadAiFoodLibrary::hours($food['parts'][0]);
            $share = $r->hourShare($d30, $now->copy()->endOfDay(), $h1, $h2);
            if ($share > 0 && $share < 0.15) {
                $tips[] = ['icon' => '⏰', 'text' => 'هالصنف ينطلب عادة وقت '.ZadAiFoodLibrary::partLabels($food['parts']).'، ومحلك يبيع في هالوقت '.round($share * 100).'٪ بس من طلباته.', 'tip' => 'اعرضه في الوقت اللي فيه زحمتك، أو روّج له لوقته.'];
            }
        }

        $status = $days === null ? 'ما انباع أبداً في آخر ٤ شهور' : ($days === 0 ? 'انباع اليوم' : 'آخر بيعة قبل '.$days.' يوم');

        return [
            'title' => '«'.$p->name_ar.'»: '.$status,
            'rows' => [
                ['k' => 'مبيعات آخر ٣٠ يوم', 'v' => $sold30.' مرة'],
                ['k' => 'الشهر اللي قبله', 'v' => $sold60.' مرة'],
                ['k' => 'السعر', 'v' => self::money((float) $p->price)],
            ],
            'tips' => $tips,
            'note' => $tips === [] ? 'السعر والصورة والمخزون والتوقيت كلها سليمة في أرقامي. فممكن السبب في الطعم أو التقديم أو إن الناس ما تعرفه: جرّب تسأل عملاءك الدائمين، أو خله تجربة مجانية صغيرة مع الطلبات.'
                : 'هذي الأسباب من أرقام محلك. وإذا كلها انحلت وما زال ضعيف، ممكن السبب في الطعم أو التقديم.',
            'chips' => ['وش ما انباع؟', 'أكثر منتج انباع'],
        ];
    }

    private function advice(ZadAiReports $r, string $clean, Carbon $now): array
    {
        $food = ZadAiFoodLibrary::find($clean);
        $d30 = $now->copy()->subDays(29)->startOfDay();
        $end = $now->copy()->endOfDay();
        if (! $food) {
            $s = $r->summary($d30, $end);

            return [
                'title' => 'ما عندي معلومات عن هالصنف في مكتبة زاد',
                'note' => 'مكتبة زاد فيها '.ZadAiFoodLibrary::count().' صنف من أشهر الأكلات والمشروبات السعودية والحجازية. وهذا اللي أقدر أقوله من أرقامك:',
                'rows' => [
                    ['k' => 'متوسط فاتورتك (آخر ٣٠ يوم)', 'v' => self::money($s['average'])],
                    ['k' => 'أزحم ساعة', 'v' => $s['peak_hour'] !== null ? self::hourLabel($s['peak_hour']) : '—'],
                ],
                'tips' => [['icon' => '💡', 'text' => 'لو أضفته، خله بسعر قريب من متوسط فاتورتك أو أقل كإضافة.', 'tip' => 'ابدأ بكمية صغيرة، وراجعني بعد أسبوعين أقولك كيف مشى.']],
                'chips' => ['أكثر منتج انباع'],
            ];
        }

        $inSeason = ZadAiFoodLibrary::inSeason($food['seasons'], $now);
        [$h1, $h2] = ZadAiFoodLibrary::hours($food['parts'][0]);
        $share = $r->hourShare($d30, $end, $h1, $h2);
        $avg = $r->summary($d30, $end)['average'];
        $products = $r->products();
        $sellsIt = $products->first(fn ($p) => (ZadAiFoodLibrary::find(ZadAiLanguage::normalize((string) $p->name_ar))['label'] ?? null) === $food['label']);
        $sameKind = $products->filter(fn ($p) => (ZadAiFoodLibrary::find(ZadAiLanguage::normalize((string) $p->name_ar))['kind'] ?? null) === $food['kind'])->count();

        $tips = [];
        $tips[] = $inSeason
            ? ['icon' => '🗓️', 'text' => 'وقته الحين: موسمه '.ZadAiFoodLibrary::seasonLabels($food['seasons']).'.', 'tip' => 'ابدأ فيه هالأسبوع قبل ذروة الطلب.']
            : ['icon' => '🗓️', 'text' => 'موسمه '.ZadAiFoodLibrary::seasonLabels($food['seasons']).'، مو الحين.', 'tip' => 'جهّزه قبل موسمه بأسبوعين بدل ما تبدأ فيه الحين.'];
        if ($share > 0) {
            $tips[] = ['icon' => '⏰', 'text' => 'ينطلب عادة وقت '.ZadAiFoodLibrary::partLabels($food['parts']).'. محلك يبيع في هالوقت '.round($share * 100).'٪ من طلباته.',
                'tip' => $share >= 0.3 ? 'جمهورك موجود في وقته 👍' : 'زحمتك في وقت ثاني، فتوقّع بداية هادية وروّج له.'];
        }
        $tips[] = ['icon' => '💰', 'text' => 'سعره المعتاد في المحلات الصغيرة '.$food['price'][0].'–'.$food['price'][1].' ر.س.',
            'tip' => $avg > 0 ? 'متوسط فاتورتك '.self::money($avg).'، فخله '.($food['kind'] === 'main' ? 'طبق رئيسي بسعر قريب منه' : 'إضافة ترفع الفاتورة').'.' : 'ابدأ بالسعر الأوسط.'];
        if ($food['pairs']) {
            $tips[] = ['icon' => '🤝', 'text' => 'يمشي مع: '.implode('، ', $food['pairs']).'.', 'tip' => 'سوّه عرض «'.$food['label'].' + '.$food['pairs'][0].'».'];
        }
        if ($sellsIt) {
            $tips[] = ['icon' => 'ℹ️', 'text' => 'عندك أصلاً «'.$sellsIt->name_ar.'» في منتجاتك.', 'tip' => 'اسألني «ليش ما انباع '.$sellsIt->name_ar.'» لو مبيعاته ضعيفة.'];
        } elseif ($sameKind > 0) {
            $tips[] = ['icon' => '📊', 'text' => 'عندك '.$sameKind.' صنف من نفس النوع ('.ZadAiFoodLibrary::kindLabel($food['kind']).').', 'tip' => 'خله يكمّلهم مو ينافسهم، بطعم أو حجم مختلف.'];
        }

        return [
            'title' => $food['label'].': '.ZadAiFoodLibrary::kindLabel($food['kind']),
            'rows' => [
                ['k' => 'عنه', 'v' => $food['note']],
                ['k' => 'موسمه', 'v' => ZadAiFoodLibrary::seasonLabels($food['seasons'])],
                ['k' => 'وقته', 'v' => ZadAiFoodLibrary::partLabels($food['parts'])],
            ],
            'tips' => $tips,
            'note' => 'جرّبه أسبوعين، وبعدها اسألني «كم انباع '.$food['label'].'» وأقولك هل يستاهل يكمل.',
            'chips' => ['أكثر منتج انباع', 'مبيعات هالشهر'],
        ];
    }

    private function help(): array
    {
        return [
            'title' => 'أقدر أساعدك في…',
            'rows' => [
                ['k' => 'المبيعات', 'v' => 'اليوم، أمس، الأسبوع، الشهر، أو من تاريخ لتاريخ'],
                ['k' => 'المنتجات', 'v' => 'الأكثر مبيعاً، واللي ما انباع، وليش'],
                ['k' => 'الموظفين', 'v' => 'مبيعات كل كاشير وفروقات الكاش'],
                ['k' => 'المحاسبة', 'v' => 'المشتريات والمصروفات المصوّرة، والمرتجعات'],
                ['k' => 'المخزون', 'v' => 'اللي خلص أو قرب يخلص'],
                ['k' => 'الفلوس', 'v' => 'هل أنا رابح؟ هدف الشهر، والضريبة'],
                ['k' => 'التخطيط', 'v' => 'وش أجهّز بكرة؟ ليش نقصت المبيعات؟'],
                ['k' => 'المنيو', 'v' => 'هندسة المنيو، وش ينطلب مع بعض، ولو رفعت سعر كم يزيد'],
                ['k' => 'المراقبة', 'v' => 'عين المالك، فحص المحل، العملاء الغايبين، الفروع'],
                ['k' => 'أفكار', 'v' => 'لو تفكر تضيف صنف، أقولك وقته وسعره'],
            ],
            'note' => 'اكتب أو سجّل بصوتك بلهجتك، وأنا أفهم.',
            'chips' => self::CHIPS,
        ];
    }

    private static function hourLabel(int $h): string
    {
        $next = ($h + 1) % 24;
        $fmt = fn (int $x) => ($x % 12 === 0 ? 12 : $x % 12).($x < 12 ? ' ص' : ' م');

        return $fmt($h).' – '.$fmt($next);
    }
}
