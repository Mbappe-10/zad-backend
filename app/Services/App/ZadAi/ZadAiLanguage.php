<?php

namespace App\Services\App\ZadAi;

use Illuminate\Support\Carbon;

/**
 * «زاد AI»: understands an owner's question in Saudi / Hijazi / everyday Arabic, typed or
 * dictated. No outside AI service: normalisation + phrase lists + date understanding.
 *
 * It only works out WHAT is asked and FOR WHICH DAYS. The numbers always come from the
 * store's own records (ZadAiReports), never from here.
 */
final class ZadAiLanguage
{
    public const TZ = 'Asia/Riyadh';

    /** Greetings and courtesy: answered politely, then removed before reading the request. */
    private const SALAM = ['السلام عليكم ورحمه الله وبركاته', 'السلام عليكم ورحمه الله', 'السلام عليكم', 'سلام عليكم', 'السلام عليك', 'سلام'];

    private const HELLO = ['صباح الخير', 'صباح النور', 'مساء الخير', 'مساء النور', 'هلا والله', 'هلا', 'اهلين', 'اهلا', 'مرحبا', 'هاي', 'يا هلا'];

    private const AFIA = ['الله يعطيك العافيه', 'يعطيك العافيه', 'الله يعطيك الف عافيه', 'يعطيك الف عافيه', 'عطاك الله العافيه', 'الله يعافيك', 'يعافيك'];

    private const POLITE = ['لو سمحت', 'لو تسمح', 'من فضلك', 'فضلا', 'بليز', 'please', 'الله يخليك', 'الله يحفظك', 'الله يسعدك', 'الله يجزاك خير',
        'جزاك الله خير', 'تكفى', 'ممكن', 'اذا ممكن', 'اذا تكرمت', 'بعد اذنك', 'يا مساعدي الذكي', 'يا مساعد الذكي', 'يا المساعد الذكي', 'يا مساعدي',
        'يا مساعد', 'مساعدي', 'يا زاد ai', 'زاد ai', 'يا زاد', 'zad ai', 'يا اخوي', 'يا اخي', 'يا غالي', 'يا حبيبي', 'يا شيخ', 'طيب', 'لو سمحتي'];

    private const THANKS = ['شكرا', 'مشكور', 'مشكوره', 'تسلم', 'تسلم يدك', 'الله يعطيك خير', 'ما قصرت', 'يعطيك خير', 'thanks', 'thank you'];

    /**
     * Phrases per request, in the normalised spelling (ة→ه, أ/إ/آ→ا, ى→ي). Order = priority when
     * several match: «اكثر كاشير» is about staff, «ليش ما انباع» is the why-analysis.
     */
    private const INTENTS = [
        'why_drop' => ['ليش نقصت', 'ليه نقصت', 'ليش قلت', 'ليش خفت', 'ليش نزلت', 'ليه نزلت', 'ليش المبيعات', 'ليه المبيعات', 'وش سبب النقص', 'سبب نقص',
            'ليش ضعيفه المبيعات', 'ليش الدخل', 'ليش الغله'],
        'pricing' => ['لو رفعت', 'لو نزلت', 'لو زدت', 'لو خليت', 'لو غيرت سعر', 'لو خفضت', 'ارفع سعر', 'انزل سعر', 'التسعير', 'تسعير'],
        'why_unsold' => ['ليش ما انباع', 'ليه ما انباع', 'ليش ما ينباع', 'ليه ما ينباع', 'ليش ماانباع', 'ليش ما يبيع', 'ليش ما طلبوه', 'ليش ما احد طلب',
            'ليش ضعيف', 'ليش قليل', 'وش السبب', 'ايش السبب', 'لماذا', 'سبب انه ما'],
        'food_advice' => ['افكر اضيف', 'ابغى اضيف', 'ابي اضيف', 'ودي اضيف', 'اضيف', 'افكر انزل', 'انزل صنف', 'افكر ابيع', 'ينفع ابيع', 'ينفع اضيف', 'وش رايك في',
            'ايش رايك في', 'رايك في', 'انصحني', 'تنصحني', 'منتج جديد', 'صنف جديد', 'متى ينباع', 'وش تعرف عن', 'ايش تعرف عن', 'تعرف '],
        'alerts' => ['التنبيهات', 'تنبيهات', 'عين المالك', 'وش صار من الموظفين', 'التحذيرات'],
        'health' => ['فحص المحل', 'افحص المحل', 'فحص', 'درجه المحل', 'تقييم المحل', 'صحه المحل', 'درجتي', 'كم درجتي'],
        'waste' => ['الهدر', 'هدر', 'التالف', 'تالف', 'الضياع', 'ضاع', 'يضيع'],
        'profit' => ['هل انا رابح', 'رابح', 'الربح', 'ربحي', 'ربح', 'ارباح', 'الارباح', 'خسران', 'خساره', 'صافي', 'التعادل', 'اغطي', 'يغطي', 'التكاليف'],
        'goal' => ['هدف', 'الهدف', 'تارجت', 'التارجت'],
        'tax' => ['الضريبه', 'ضريبه', 'الاقرار', 'اقرار', 'الزكاه', 'زكاه', 'vat'],
        'forecast' => ['بكره', 'بكرا', 'باكر', 'وش اجهز', 'ايش اجهز', 'كم اجهز', 'التوقع', 'توقع', 'اتوقع'],
        'pairs' => ['مع بعض', 'ينطلب مع', 'يطلبون معه', 'ياخذون معه', 'كومبو', 'combo', 'وجبه مجمعه'],
        'menu' => ['هندسه المنيو', 'نجوم المنيو', 'هندسه', 'المنيو'],
        'customers' => ['العملاء', 'عملاء', 'الزباين', 'زباين', 'غابوا', 'ما رجعوا', 'الدائمين', 'الغايبين', 'غايبين'],
        'branches' => ['الفروع', 'فروع', 'فرع', 'الاجهزه', 'الاجهزة', 'اجهزه'],
        'status' => ['وش وضعي', 'ايش وضعي', 'وضعي', 'كيف الوضع', 'وش الوضع', 'ايش الوضع', 'ملخص سريع', 'بجمله', 'كيف المحل', 'كيف الشغل', 'وش الاخبار', 'طمني'],
        'staff' => ['الكاشيرات', 'كاشير', 'الكاشير', 'الموظفين', 'موظفين', 'الموظف', 'موظف', 'العمال', 'مين باع', 'من باع', 'مين اكثر واحد', 'مين الاشطر',
            'الورديات', 'ورديه', 'الورديه'],
        'purchases' => ['مشتريات', 'المشتريات', 'اشترى', 'اشترينا', 'اشتريت', 'شرينا', 'فواتير', 'الفواتير', 'فاتوره', 'المحاسب', 'محاسب', 'موردين',
            'المورد', 'مورد', 'توريد'],
        'expenses' => ['مصاريف', 'المصاريف', 'مصروف', 'مصروفات', 'صرفنا', 'صرفت', 'ايجار', 'كهربا', 'رواتب', 'الغاز', 'غاز'],
        'stock' => ['مخزون', 'المخزون', 'المخزن', 'الكميات', 'كميه', 'قرب يخلص', 'قربت تخلص', 'خلص', 'خلصت', 'نواقص', 'ناقص', 'باقي كم', 'stock'],
        'returns' => ['مرتجع', 'مرتجعات', 'المرتجعات', 'استرجاع', 'ارجاع', 'رجعوا'],
        'unsold' => ['ما انباع', 'ماانباع', 'ما انباعت', 'ما ينباع', 'ماينباع', 'ما تباع', 'ما بيع', 'محد طلب', 'ما احد طلب', 'ما حد طلب', 'ما طلبوه',
            'راكد', 'الراكد', 'بايت', 'ما مشي', 'مو ماشي', 'ما مشى', 'اقل مبيع', 'اقل شي', 'اقل منتج', 'الاضعف', 'ضعيف'],
        'top' => ['اكثر شي', 'اكثر منتج', 'اكثر صنف', 'اكثر طبق', 'الاكثر', 'اكثر', 'الاول في', 'افضل منتج', 'افضل صنف', 'اقوى', 'وش ماشي', 'ايش ماشي',
            'الطالع', 'اعلى مبيع', 'توب', 'top', 'ينطلب', 'يطلبونه', 'طلبوه كثير'],
        'summary' => ['تقرير', 'مبيعات', 'المبيعات', 'مبيع', 'بعنا', 'بعت', 'بعناه', 'الدخل', 'دخل', 'غله', 'الغله', 'ايراد', 'ايرادات', 'كم طلعنا',
            'كم جبنا', 'حصيله', 'الحصيله', 'وش صار', 'ايش صار', 'ملخص', 'كم البيع', 'الكاش', 'كم سوينا', 'كم دخلنا'],
        'help' => ['وش تقدر', 'ايش تقدر', 'تقدر تسوي', 'وش تسوي', 'ايش تسوي', 'مساعده', 'help', 'كيف استخدمك', 'كيف استخدم', 'وش اسالك', 'ايش اسالك'],
    ];

    private const WEEKDAYS = [
        'الاحد' => Carbon::SUNDAY, 'الاثنين' => Carbon::MONDAY, 'الاتنين' => Carbon::MONDAY, 'الثلاثاء' => Carbon::TUESDAY, 'الثلاثا' => Carbon::TUESDAY,
        'الاربعاء' => Carbon::WEDNESDAY, 'الاربعا' => Carbon::WEDNESDAY, 'الخميس' => Carbon::THURSDAY, 'الجمعه' => Carbon::FRIDAY, 'السبت' => Carbon::SATURDAY,
    ];

    /** Arabic text as the phrase lists spell it. Kept intentionally forgiving for dictation. */
    public static function normalize(string $text): string
    {
        $t = mb_strtolower(trim($text));
        $t = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $t) ?? $t; // harakat + tatweel
        $t = strtr($t, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', 'ؤ' => 'و', 'ئ' => 'ي',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', '،' => ' ', '؟' => ' ']);
        $t = preg_replace('/(\p{L})\1{2,}/u', '$1', $t) ?? $t; // «تقريييير» → «تقرير»
        $t = preg_replace('/[^\p{L}\p{N}\/\-\s]/u', ' ', $t) ?? $t;

        return trim(preg_replace('/\s+/u', ' ', $t) ?? $t);
    }

    /**
     * @return array{text:string,clean:string,salam:bool,hello:bool,afia:bool,thanks:bool,polite:bool}
     */
    public static function courtesy(string $text): array
    {
        $clean = ' '.self::normalize($text).' ';
        $found = ['salam' => false, 'hello' => false, 'afia' => false, 'thanks' => false, 'polite' => false];
        foreach (['salam' => self::SALAM, 'hello' => self::HELLO, 'afia' => self::AFIA, 'thanks' => self::THANKS, 'polite' => self::POLITE] as $key => $list) {
            foreach ($list as $phrase) {
                $p = ' '.self::normalize($phrase).' ';
                if (str_contains($clean, $p)) {
                    $found[$key] = true;
                    $clean = str_replace($p, ' ', $clean);
                }
            }
        }

        return ['text' => $text, 'clean' => trim(preg_replace('/\s+/u', ' ', $clean) ?? $clean)] + $found;
    }

    /** The request, or null when the message holds none (only a greeting, or nothing we know). */
    public static function intent(string $clean): ?string
    {
        $t = ' '.$clean.' ';
        foreach (self::INTENTS as $intent => $phrases) {
            foreach ($phrases as $phrase) {
                $n = self::normalize($phrase);
                if (str_contains($t, ' '.$n) || str_contains($t, ' و'.$n)) {
                    return $intent;
                }
            }
        }

        return null;
    }

    /**
     * The days asked about, in Riyadh time. Null when the message names no period (the caller
     * then uses the request's default, or the previous question's period for a follow-up).
     *
     * @return array{from:Carbon,to:Carbon,label:string,key:string}|null
     */
    public static function period(string $clean, ?Carbon $now = null): ?array
    {
        $now = ($now ?? now())->copy()->setTimezone(self::TZ);
        $t = ' '.$clean.' ';
        $day = fn (Carbon $d, string $label, string $key) => ['from' => $d->copy()->startOfDay(), 'to' => $d->copy()->endOfDay(), 'label' => $label, 'key' => $key];
        // «وأمس» / «فالشهر»: a joined و or ف still counts.
        $has = fn (array $ps) => collect($ps)->contains(fn ($p) => str_contains($t, ' '.$p) || str_contains($t, ' و'.$p) || str_contains($t, ' ف'.$p));

        // «من 1 لين 15» (this month) or «من 1/12 الى 15/12».
        if (preg_match('/من (\d{1,2})(?:\/(\d{1,2}))? (?:لين|لا|الى|الين|حتى|ل|لغايه|لغايت) ?(\d{1,2})(?:\/(\d{1,2}))?/u', $clean, $m)) {
            $fromMonth = (int) ($m[2] ?: $now->month);
            $toMonth = (int) (($m[4] ?? '') ?: $fromMonth);
            $from = self::safeDate($now->year, $fromMonth, (int) $m[1]);
            $to = self::safeDate($now->year, $toMonth, (int) $m[3]);
            if ($from && $to) {
                if ($from->greaterThan($now)) {
                    $from->subYear();
                    $to->subYear();
                }
                if ($to->lessThan($from)) {
                    [$from, $to] = [$to, $from];
                }

                return ['from' => $from->startOfDay(), 'to' => $to->endOfDay(), 'label' => 'من '.$from->format('j/n').' إلى '.$to->format('j/n'), 'key' => 'range'];
            }
        }
        if (preg_match('/(?:اخر|آخر) (\d{1,3}) ?(?:يوم|ايام)/u', $clean, $m)) {
            $n = max(1, min(366, (int) $m[1]));

            return ['from' => $now->copy()->subDays($n - 1)->startOfDay(), 'to' => $now->copy()->endOfDay(), 'label' => 'آخر '.$n.' يوم', 'key' => 'last_n'];
        }
        if ($has(['اول امس', 'قبل امس', 'اول البارحه'])) {
            return $day($now->copy()->subDays(2), 'أول أمس', 'day_before');
        }
        if ($has(['امس', 'البارحه', 'البارح', 'مبارح'])) {
            return $day($now->copy()->subDay(), 'أمس', 'yesterday');
        }
        if ($has(['الاسبوع الماضي', 'الاسبوع اللي فات', 'الاسبوع الي فات', 'الاسبوع السابق', 'الاسبوع اللي راح', 'اسبوع اللي فات'])) {
            $start = $now->copy()->startOfWeek(Carbon::SUNDAY)->subWeek();

            return ['from' => $start, 'to' => $start->copy()->addDays(6)->endOfDay(), 'label' => 'الأسبوع الماضي', 'key' => 'last_week'];
        }
        if ($has(['اخر اسبوع', 'اخر 7'])) {
            return ['from' => $now->copy()->subDays(6)->startOfDay(), 'to' => $now->copy()->endOfDay(), 'label' => 'آخر ٧ أيام', 'key' => 'last_7'];
        }
        if ($has(['هالاسبوع', 'هذا الاسبوع', 'هذي الاسبوع', 'الاسبوع', 'اسبوعي', 'اسبوع'])) {
            return ['from' => $now->copy()->startOfWeek(Carbon::SUNDAY), 'to' => $now->copy()->endOfDay(), 'label' => 'هذا الأسبوع', 'key' => 'this_week'];
        }
        if ($has(['الشهر الماضي', 'الشهر اللي فات', 'الشهر الي فات', 'الشهر السابق', 'الشهر اللي راح', 'شهر اللي فات'])) {
            $start = $now->copy()->startOfMonth()->subMonthNoOverflow();

            return ['from' => $start, 'to' => $start->copy()->endOfMonth(), 'label' => 'الشهر الماضي', 'key' => 'last_month'];
        }
        if ($has(['هالشهر', 'هذا الشهر', 'الشهر', 'شهري', 'الشهريه', 'شهريا', 'شهر'])) {
            return ['from' => $now->copy()->startOfMonth(), 'to' => $now->copy()->endOfDay(), 'label' => 'هذا الشهر', 'key' => 'this_month'];
        }
        if ($has(['هالسنه', 'هذي السنه', 'هذه السنه', 'السنه', 'سنوي'])) {
            return ['from' => $now->copy()->startOfYear(), 'to' => $now->copy()->endOfDay(), 'label' => 'هذه السنة', 'key' => 'this_year'];
        }
        foreach (self::WEEKDAYS as $name => $dow) {
            if (str_contains($t, ' '.$name.' ') || str_contains($t, ' يوم '.$name)) {
                $d = $now->dayOfWeek === $dow ? $now->copy() : $now->copy()->previous($dow);

                return $day($d, 'يوم '.self::dayName($dow).' '.$d->format('j/n'), 'weekday');
            }
        }
        if ($has(['اليوم', 'هاليوم', 'لليوم', 'اليومي', 'يومي', 'الحين'])) {
            return $day($now, 'اليوم', 'today');
        }

        return null;
    }

    /** @return array{from:Carbon,to:Carbon,label:string,key:string} */
    public static function defaultPeriod(string $intent, ?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy()->setTimezone(self::TZ);
        if (in_array($intent, ['why_unsold', 'food_advice', 'pricing', 'menu', 'pairs'], true)) {
            return ['from' => $now->copy()->subDays(29)->startOfDay(), 'to' => $now->copy()->endOfDay(), 'label' => 'آخر ٣٠ يوم', 'key' => 'last_30'];
        }

        return ['from' => $now->copy()->startOfDay(), 'to' => $now->copy()->endOfDay(), 'label' => 'اليوم', 'key' => 'today'];
    }

    public static function dayName(int $dow): string
    {
        return ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'][$dow] ?? '';
    }

    private static function safeDate(int $y, int $m, int $d): ?Carbon
    {
        if ($m < 1 || $m > 12 || $d < 1 || $d > 31 || ! checkdate($m, $d, $y)) {
            return null;
        }

        return Carbon::create($y, $m, $d, 0, 0, 0, self::TZ);
    }
}
