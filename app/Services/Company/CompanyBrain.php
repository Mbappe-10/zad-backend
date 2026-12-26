<?php

namespace App\Services\Company;

use App\Services\App\ZadAi\ZadAiLanguage;
use App\Services\Marketers\MarketerLedger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * «زاد AI» for the owner: understands a question in everyday Arabic and answers from the platform's own
 * numbers. No outside service, no guessing: what it does not know, it says. It reads, it never acts.
 */
class CompanyBrain
{
    /** Order is priority. The spelling is ZadAiLanguage::normalize()'s. */
    private const ASKS = [
        'act' => ['احذف', 'امسح', 'الغ الطلب', 'الغي الطلب', 'ارسل', 'حول فلوس', 'غير السعر', 'عدل السعر', 'وقف الكوبون', 'سوي خصم'],
        'risk' => ['مخاطر', 'المخاطر', 'مشاكل', 'المشاكل', 'خطر', 'يحتاجني', 'يحتاج متابعه', 'وش ناقص', 'انتبه'],
        'late' => ['متاخر', 'المتاخره', 'متاخره', 'تاخر', 'ما ردت', 'ما رد', 'تنتظر', 'معلقه', 'المعلقه'],
        'nodriver' => ['بدون مندوب', 'ما له مندوب', 'مالها مندوب', 'ينتظر مندوب', 'جاهز'],
        'unpaid' => ['ما اكتمل', 'ماكتمل', 'محاولات', 'ما دفع', 'ما دفعوا', 'دفع ناقص', 'وقفوا عند الدفع'],
        'cancel' => ['ملغي', 'الملغيه', 'الغاء', 'الالغاء', 'تلغي', 'انلغت', 'انلغي', 'مسترد', 'استرجاع', 'المستردات'],
        'profit' => ['ربح', 'الربح', 'ارباح', 'ربحت', 'صافي', 'خسران', 'خساره'],
        'marketers' => ['مسوق', 'المسوقين', 'مسوقين', 'العموله', 'عمولات'],
        'coupons' => ['كوبون', 'الكوبونات', 'كوبونات', 'عروض', 'العروض', 'خصم', 'الخصومات'],
        'products' => ['صنف', 'اصناف', 'الاصناف', 'منتج', 'المنتجات', 'ينطلب', 'ينباع', 'اكثر شي', 'طبق'],
        'drivers' => ['المناديب', 'مندوب', 'مناديب', 'السواق', 'التوصيل'],
        'stores' => ['الاسر', 'اسره', 'اسر', 'المتاجر', 'متجر', 'متاجر'],
        'support' => ['الدعم', 'تذاكر', 'تذكره', 'شكاوي', 'شكوي', 'بلاغات'],
        'payouts' => ['سحب', 'السحب', 'تحويلات', 'مستحقات', 'صرف'],
        'leads' => ['شراكه', 'شراكات', 'محل', 'محلات', 'فرصه', 'الفرص', 'فرص', 'عملاء محتملين'],
        'news' => ['اخبار', 'الاخبار', 'خبر', 'الباحث'],
        'sales' => ['مبيعات', 'المبيعات', 'دخل', 'الدخل', 'ايراد', 'الايراد', 'بعنا', 'كم دخلنا', 'المدفوع', 'فلوس'],
        'orders' => ['طلب', 'طلبات', 'الطلبات', 'طلبيه', 'الطلبت'],
        'summary' => ['وضعنا', 'الوضع', 'وضعي', 'ملخص', 'تقرير', 'كيف اليوم', 'كيف الشغل', 'وش صار', 'ايش صار', 'طمني', 'كيف الامور'],
        'help' => ['وش تقدر', 'ايش تقدر', 'تقدر تسوي', 'مساعده', 'وش اسالك', 'كيف استخدمك'],
    ];

    /** What each page is about: its number first, then its ready questions. */
    public const PAGES = [
        'orders' => ['كم الطلبات اليوم؟', 'وش الطلبات المتأخرة؟', 'كم الملغي هالأسبوع؟'],
        'families' => ['مين أنشط الأسر هالأسبوع؟', 'وش الطلبات المتأخرة؟'],
        'products' => ['وش أكثر صنف ينطلب هالأسبوع؟', 'وش أكثر صنف هالشهر؟'],
        'drivers' => ['كيف المناديب اليوم؟', 'فيه طلب بدون مندوب؟'],
        'money' => ['كم المبيعات اليوم؟', 'كم المبيعات أمس؟', 'كم دفع ما اكتمل هالأسبوع؟'],
        'marketing' => ['كيف الكوبونات هالأسبوع؟', 'كيف المسوّقين؟', 'وش أكثر صنف ينطلب هالأسبوع؟'],
        'support' => ['كيف الدعم؟', 'وش المخاطر؟'],
        'team' => ['وش وضعنا اليوم؟', 'وش المخاطر؟', 'وش الفرص؟'],
    ];

    /** The department's answer when the question names nothing else. */
    private const DEPARTMENTS = ['operations' => 'late', 'marketing' => 'coupons', 'finance' => 'sales', 'strategy' => 'risk', 'general' => 'summary'];

    public function __construct(private readonly CompanyNumbers $n, private readonly CompanyWatch $watch) {}

    /** @return array{text: string, facts: list<string>, asked: ?string} */
    public function answer(string $question, ?string $department = null, ?string $previous = null): array
    {
        $c = ZadAiLanguage::courtesy($question);
        $q = $c['clean'];
        $period = ZadAiLanguage::period($q);
        $ask = $this->intent($q);
        // «وأمس؟» after a question keeps the same subject.
        if ($ask === null && $period !== null && $previous !== null && isset(self::ASKS[$previous]) && count(explode(' ', $q)) < 4) {
            $ask = $previous;
        }
        if ($ask === null && $department !== null && preg_match('/وضع|كيف|وش|ايش|عندك|جديد|رايك|اخبار/u', $q) === 1) {
            $ask = self::DEPARTMENTS[$department] ?? 'summary';
        }
        $hello = trim(($c['salam'] ? 'وعليكم السلام ورحمة الله. ' : ($c['hello'] ? 'هلا فيك. ' : '')).($c['thanks'] ? 'العفو. ' : ''));
        if ($ask === null) {
            return ['text' => $hello !== '' && $q === '' ? $hello.' اسألني عن الطلبات أو المبيعات أو المخاطر.'
                : trim($hello."\n".'هذا السؤال ما أعرف له جواب من أرقام المنصة، وما أبغى أخمّن عليك. جرّب: «كم الطلبات اليوم؟» أو «وش المخاطر؟».'), 'facts' => [], 'asked' => null];
        }
        $week = in_array($ask, ['products', 'stores', 'cancel', 'unpaid', 'coupons', 'marketers'], true);
        $now = now(ZadAiLanguage::TZ);
        $period ??= $week ? ['from' => $now->copy()->subDays(6)->startOfDay(), 'to' => $now->copy()->endOfDay(), 'label' => 'آخر 7 أيام', 'key' => 'last_7']
            : ZadAiLanguage::defaultPeriod('summary');
        [$text, $facts] = $this->{'say'.ucfirst($ask)}($period);

        return ['text' => trim($hello."\n".$text), 'facts' => $facts, 'asked' => in_array($ask, ['act', 'help'], true) ? null : $ask];
    }

    private function intent(string $q): ?string
    {
        $t = ' '.$q.' ';
        foreach (self::ASKS as $ask => $phrases) {
            foreach ($phrases as $phrase) {
                foreach (['', 'و', 'ال', 'ب', 'ل'] as $joined) {
                    if (str_contains($t, ' '.$joined.$phrase.' ')) {
                        return $ask;
                    }
                }
            }
        }

        return null;
    }

    public static function orders(int $n): string
    {
        return match (true) {
            $n === 0 => 'ولا طلب', $n === 1 => 'طلب واحد', $n === 2 => 'طلبين', $n < 11 => $n.' طلبات', default => $n.' طلب'
        };
    }

    public static function riyals(float $v): string
    {
        return MarketerLedger::money(round($v, 2)).' ريال';
    }

    public static function minutes(mixed $since): string
    {
        $m = max(0, (int) Carbon::parse($since)->diffInMinutes(now()));

        return $m < 60 ? $m.' دقيقة' : ($m < 1440 ? intdiv($m, 60).' ساعة' : intdiv($m, 1440).' يوم');
    }

    private function sayAct(array $p): array
    {
        return ['أنا أقرأ وأقترح بس، وما أنفّذ ولا أحذف ولا أرسل. افتح الصفحة المطلوبة ونفّذها بنفسك.', []];
    }

    private function sayHelp(array $p): array
    {
        return ['اسألني عن: الطلبات، المبيعات، المتأخر، المناديب، الملغي، الدفع اللي ما اكتمل، الأصناف، الأسر، الكوبونات، المسوّقين، الدعم، السحوبات، المخاطر، والفرص. وتقدر تقول اليوم أو أمس أو هالأسبوع أو هالشهر.', []];
    }

    private function saySales(array $p): array
    {
        $s = $this->n->sales($p);
        $text = "المدفوع {$p['label']}: ".self::riyals($s['total']).' من '.self::orders($s['orders']).'.';
        if ($s['orders'] > 0) {
            $text .= "\nمنها منتجات ".self::riyals($s['products']).'، وتوصيل '.self::riyals($s['delivery']).($s['discount'] > 0 ? '، بعد خصم '.self::riyals($s['discount']) : '').'.';
        }

        return [$text, ['الطلبات المدفوعة وغير الملغية في السوق، بتاريخ إنشاء الطلب. مبيعات الكاشير ما تدخل.']];
    }

    private function sayOrders(array $p): array
    {
        $s = $this->n->sales($p);
        $c = $this->n->cancelled($p);

        return ["{$p['label']}: ".self::orders($s['orders']).' مدفوع، بقيمة '.self::riyals($s['total']).'. والملغي أو المسترد '.$c['cancelled'].'.', []];
    }

    private function sayLate(array $p): array
    {
        $rows = $this->n->waiting();
        if ($rows->isEmpty()) {
            return ['ما فيه طلب مدفوع ينتظر رد الأسرة أكثر من '.CompanyNumbers::LATE_MINUTES.' دقايق.', []];
        }

        return [self::orders($rows->count()).' تنتظر رد الأسرة:'."\n".$rows->take(6)->map(fn ($o): string => "{$o->number} عند {$o->store}، من ".self::minutes($o->created_at))->implode("\n"),
            $rows->map(fn ($o): string => "{$o->number} · {$o->store} · ".self::riyals((float) $o->total))->all()];
    }

    private function sayNodriver(array $p): array
    {
        $rows = $this->n->withoutDriver();
        if ($rows->isEmpty()) {
            return ['ما فيه طلب جاهز بدون مندوب.', []];
        }

        return [self::orders($rows->count()).' جاهز بدون مندوب:'."\n".$rows->take(6)->map(fn ($o): string => "{$o->number} من {$o->store}، من ".self::minutes($o->ready_at ?? $o->updated_at))->implode("\n"), []];
    }

    private function sayUnpaid(array $p): array
    {
        $u = $this->n->unfinishedPayments($p);

        return ["وصلوا صفحة الدفع وما دفعوا {$p['label']}: ".self::orders($u['orders']).'، بقيمة '.self::riyals($u['total']).'.', ['طلبات فتحت الدفع ومر عليها نص ساعة وما اندفعت.']];
    }

    private function sayCancel(array $p): array
    {
        $c = $this->n->cancelled($p);
        if ($c['all'] === 0) {
            return ["ما فيه طلبات مدفوعة {$p['label']}.", []];
        }

        return ["الملغي أو المسترد {$p['label']}: {$c['cancelled']} من {$c['all']}، يعني {$c['percent']}٪.",
            $c['rows']->map(fn ($o): string => "{$o->number} · {$o->store} · ".self::riyals((float) $o->total))->all()];
    }

    private function sayProfit(array $p): array
    {
        $s = $this->n->sales($p);

        return ["ما أقدر أعطيك ربح دقيق، لأن مصاريفك مو كلها عندي. اللي أعرفه إن المدفوع {$p['label']} ".self::riyals($s['total']).'، وأغلبه مستحق للأسر والمناديب. عمولات زاد في صفحة العمولات.', []];
    }

    private function sayProducts(array $p): array
    {
        $rows = $this->n->topProducts($p);

        return [$rows->isEmpty() ? "ما فيه مبيعات {$p['label']}." : "الأكثر طلباً {$p['label']}:\n".$rows->values()->map(fn ($r, $i): string => ($i + 1).". {$r->name}: ".(int) $r->pieces.' حبة في '.self::orders((int) $r->orders))->implode("\n"), []];
    }

    private function sayStores(array $p): array
    {
        $rows = $this->n->topStores($p);

        return [$rows->isEmpty() ? "ما فيه طلبات مدفوعة {$p['label']}." : "أنشط المتاجر {$p['label']}:\n".$rows->values()->map(fn ($r, $i): string => ($i + 1).". {$r->name}: ".self::orders((int) $r->orders).'، '.self::riyals((float) $r->total))->implode("\n"), []];
    }

    private function sayDrivers(array $p): array
    {
        $rows = $this->n->drivers($p);
        $wait = $this->n->withoutDriver()->count();

        return [($rows->isEmpty() ? "ما فيه توصيل {$p['label']}." : "المناديب {$p['label']}:\n".$rows->map(fn ($r): string => "{$r->name}: ".self::orders((int) $r->orders))->implode("\n"))
            .($wait > 0 ? "\nوفيه ".self::orders($wait).' جاهز بدون مندوب.' : ''), []];
    }

    private function sayCoupons(array $p): array
    {
        $rows = $this->n->coupons($p);
        $ending = $this->n->endingCoupons();
        $name = fn (string $code): string => preg_match('/^OFFER-(\d+)$/', $code, $m) === 1 ? 'عرض «'.(DB::table('market_offers')->where('id', $m[1])->value('title') ?? $code).'»' : $code;

        return [($rows->isEmpty() ? "ما استُخدم كوبون ولا عرض في طلب مدفوع {$p['label']}." : "الكوبونات والعروض {$p['label']}:\n".$rows->map(fn ($r): string => $name((string) $r->code).': '.(int) $r->uses.' استخدام، خصم '.self::riyals((float) $r->cost).'، مبيعات '.self::riyals((float) $r->sales))->implode("\n"))
            .($ending->isEmpty() ? '' : "\nينتهي قريب: ".$ending->map(fn (array $c): string => "{$c['code']} ({$c['ends']})")->implode('، ')), []];
    }

    private function sayMarketers(array $p): array
    {
        $rows = DB::table('marketer_orders as m')->join('marketers as k', 'k.id', '=', 'm.marketer_id')->join('orders as o', 'o.id', '=', 'm.order_id')
            ->where('o.payment_status', 'paid')->whereNotIn('o.status', \App\Models\Order::cancelledStatuses())
            ->whereBetween('o.created_at', [$p['from']->copy()->utc(), $p['to']->copy()->utc()])
            ->groupBy('k.id', 'k.name')->selectRaw('k.name as name, COUNT(*) as orders, SUM(o.subtotal) as sales')->orderByDesc('orders')->limit(5)->get();
        $all = DB::table('marketers')->count();

        return ["المسوّقين المسجلين: {$all}.".($rows->isEmpty() ? " ما جابوا طلبات {$p['label']}." : "\n{$p['label']}:\n".$rows->map(fn ($r): string => "{$r->name}: ".self::orders((int) $r->orders).'، مبيعات '.self::riyals((float) $r->sales))->implode("\n")), []];
    }

    private function saySupport(array $p): array
    {
        $t = $this->n->openTickets();

        return ["التذاكر المفتوحة: {$t['open']}".($t['old'] > 0 ? "، منها {$t['old']} لها أكثر من يوم بدون رد." : '.'), []];
    }

    private function sayPayouts(array $p): array
    {
        $r = $this->n->pendingPayouts();

        return ["طلبات السحب اللي تنتظرك: {$r['count']}، بقيمة ".self::riyals($r['total']).'.', []];
    }

    private function sayLeads(array $p): array
    {
        $rows = DB::table('company_leads')->where('status', 'new')->orderByDesc('id')->limit(3)->get();

        return [$rows->isEmpty() ? 'ما عندي محلات جديدة. أضفها من تبويب «الفرص».' : "محلات ما تواصلت معها:\n".$rows->map(fn ($l): string => "{$l->name}: {$l->phone}\n{$l->reason}")->implode("\n\n"), []];
    }

    private function sayNews(array $p): array
    {
        $rows = DB::table('company_news')->whereNull('hidden_at')->orderByDesc('published_at')->limit(3)->get();

        return [$rows->isEmpty() ? 'ما وصلت أخبار. أضف روابط تنبيهات جوجل من تبويب «الباحث».' : "آخر الأخبار (تأكد من المصدر):\n".$rows->map(fn ($r): string => $r->title)->implode("\n"), $rows->pluck('url')->all()];
    }

    private function sayRisk(array $p): array
    {
        $rows = collect($this->watch->look());
        if ($rows->isEmpty()) {
            return ['ما لقيت شي يحتاجك الآن: الطلبات والمناديب والدعم والسحوبات كلها تمام.', []];
        }

        return ['يحتاجك الآن:'."\n".$rows->take(5)->values()->map(fn (array $f, int $i): string => ($i + 1).". {$f['title']}")->implode("\n")."\nتلقى اقتراح لكل واحد في «الاعتمادات».", $rows->flatMap(fn (array $f): array => array_slice($f['facts'], 0, 3))->values()->all()];
    }

    private function saySummary(array $p): array
    {
        [$orders] = $this->sayOrders($p);
        $late = $this->n->waiting()->count();
        $drivers = $this->n->withoutDriver()->count();
        $top = $this->n->topProducts($p, 1)->first();

        return [$orders."\n".($late + $drivers > 0 ? 'يحتاجك الآن: '.self::orders($late).' تنتظر رد الأسرة، و'.self::orders($drivers).' بدون مندوب.' : 'ما فيه طلب متأخر ولا طلب بدون مندوب.')
            .($top ? "\nالأكثر طلباً: {$top->name}." : ''), []];
    }

    /** The general manager's one report for the morning. */
    public function morning(): string
    {
        $now = now(ZadAiLanguage::TZ);
        $day = fn (int $ago): array => ['from' => $now->copy()->subDays($ago)->startOfDay(), 'to' => $now->copy()->subDays($ago)->endOfDay(), 'label' => $ago === 1 ? 'أمس' : 'نفس اليوم الأسبوع الماضي', 'key' => 'day'];
        $yesterday = $this->n->sales($day(1));
        $before = $this->n->sales($day(8));
        $findings = collect($this->watch->look());
        $top = $this->n->topProducts($day(1), 1)->first();
        $lines = ['صباح الخير. هذا تقرير اليوم:', 'أمس: '.self::orders($yesterday['orders']).' مدفوع، بقيمة '.self::riyals($yesterday['total']).'.',
            'نفس اليوم الأسبوع الماضي: '.self::orders($before['orders']).'، '.self::riyals($before['total']).'.'];
        if ($top) {
            $lines[] = "الأكثر طلباً أمس: {$top->name}.";
        }
        $lines[] = $findings->isEmpty() ? 'ما فيه شي يحتاجك الآن.' : 'يحتاجك: '.$findings->take(3)->pluck('title')->implode('، ').'.';
        $follow = DB::table('company_leads')->where('status', 'contacted')->where('contacted_at', '<=', now()->subDays(2))->pluck('name');
        if ($follow->isNotEmpty()) {
            $lines[] = 'محلات مر عليها يومين بدون نتيجة: '.$follow->take(3)->implode('، ').'.';
        }

        return implode("\n", $lines);
    }
}
