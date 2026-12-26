<?php

namespace App\Services\Market;

use App\Models\MarketMessageSetting;
use App\Models\MarketOffer;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * «زاد AI» for the offers page: rules over ZAD Sync's own last 30 days, no outside service.
 * Every suggestion states the number behind it and is sized so the smallest qualifying order still
 * makes a profit at ZAD Sync's lowest commission rate. It only suggests; the owner approves.
 */
class MarketOfferAdvisor
{
    private const DAYS = ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];

    /** The profit left on the smallest order, on top of the offer and the gateway fee. */
    private const KEEP = 4.0;

    public function __construct(private readonly MarketOfferService $offers) {}

    /** @return array{note: string, suggestions: list<array>} */
    public function suggest(int $count, ?string $topic = null, ?int $day = null): array
    {
        $day ??= now('Asia/Riyadh')->dayOfWeek;
        $n = $this->numbers();
        $rate = $this->offers->lowestCommissionPercent();
        $gate = MarketMessageSetting::current()->gateway_fee;
        $used = MarketOffer::query()->where('is_active', true)->pluck('title')->all();

        $ideas = [];
        foreach ($this->ideas($n, $day) as $idea) {
            $cost = (float) ($idea['max_cost'] ?? 0);
            if ($idea['kind'] !== 'message') {
                if ($rate <= 0) {
                    continue;
                }
                // Raise the smallest order until the offer pays for itself, rounded up to the next 10.
                $idea['min_subtotal'] = max($idea['min_subtotal'], ceil(($cost + $gate + self::KEEP) / ($rate / 100) / 10) * 10);
            }
            $min = (int) $idea['min_subtotal'];
            foreach (['title', 'subtitle', 'details'] as $field) {
                $idea[$field] = str_replace('{min}', (string) $min, (string) $idea[$field]);
            }
            if (in_array($idea['title'], $used, true) || ($topic !== null && $topic !== '' && ! in_array($topic, $idea['topics'], true))) {
                continue;
            }
            $idea['lowest_profit'] = $idea['kind'] === 'message' ? null
                : $this->offers->lowestProfit($idea['kind'], $min, $cost, $idea['percent'] ?? null, $rate);
            $ideas[] = $idea;
        }

        // Fits today first, then a different order every day so the page is not the same list forever.
        $seed = (int) now('Asia/Riyadh')->format('z');
        usort($ideas, fn (array $a, array $b): int => [$b['fits'], crc32($a['key'].$seed)] <=> [$a['fits'], crc32($b['key'].$seed)]);
        $ideas = array_map(fn (array $i): array => array_diff_key($i, ['fits' => 1]), array_slice($ideas, 0, max(1, min(8, $count))));

        $note = $n['orders'] === 0
            ? 'ما فيه طلبات مدفوعة في آخر 30 يوم، فالاقتراحات عامة وما هي مبنية على أرقامك.'
            : "مبنية على {$n['orders']} طلب مدفوع في آخر 30 يوم، ليوم ".self::DAYS[$day].'.';
        if ($rate <= 0) {
            $note .= ' عمولة زاد على إحدى الباقات صفر، فأقترح رسائل بدون خصم بس.';
        }

        return ['note' => $note, 'suggestions' => $ideas, 'numbers' => $n];
    }

    private function numbers(): array
    {
        $since = now()->subDays(30);
        $paid = fn () => DB::table('orders as o')->join('stores as s', 's.id', '=', 'o.store_id')
            ->where('o.payment_status', Order::PAYMENT_PAID)->where('o.created_at', '>=', $since)->whereNull('o.deleted_at')
            ->whereNotIn('o.status', [Order::STATUS_CANCELLED, Order::STATUS_REJECTED])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('partner_accounts as p')->whereColumn('p.productive_family_id', 's.productive_family_id'));

        $rows = $paid()->get(['o.id', 'o.subtotal', 'o.delivery_fee', 'o.created_at']);
        $items = $paid()->join('order_items as i', 'i.order_id', '=', 'o.id')
            ->groupBy('i.product_id')->selectRaw('i.product_id, SUM(i.quantity) as sold')->orderByDesc('sold')->get();
        $top = $items->isNotEmpty() ? DB::table('products')->where('id', $items->first()->product_id)->value('name_ar') : null;
        $quiet = DB::table('products as p')->join('stores as s', 's.id', '=', 'p.store_id')
            ->where('p.status', 'active')->where('p.is_available', true)->whereNull('p.deleted_at')->where('s.status', 'active')->whereNull('s.deleted_at')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('partner_accounts as a')->whereColumn('a.productive_family_id', 's.productive_family_id'))
            ->whereNotIn('p.id', $items->pluck('product_id')->all())
            ->orderByDesc('p.id')->first(['p.name_ar', 's.name_ar as store']);
        $week = array_fill(0, 7, 0);
        foreach ($rows as $row) {
            $week[\Illuminate\Support\Carbon::parse($row->created_at)->timezone('Asia/Riyadh')->dayOfWeek]++;
        }

        return [
            'orders' => $rows->count(),
            'average' => $rows->isEmpty() ? 0.0 : round((float) $rows->avg('subtotal'), 2),
            'average_delivery' => $rows->isEmpty() ? 0.0 : round((float) $rows->avg('delivery_fee'), 2),
            'pieces' => $rows->isEmpty() ? 0.0 : round($items->sum('sold') / $rows->count(), 1),
            'small' => $rows->filter(fn ($r) => (float) $r->subtotal < 80)->count(),
            'busiest' => $rows->isEmpty() ? null : (int) array_search(max($week), $week, true),
            'quietest' => $rows->isEmpty() ? null : (int) array_search(min($week), $week, true),
            'top' => $top, 'quiet_product' => $quiet?->name_ar, 'quiet_store' => $quiet?->store,
        ];
    }

    private function ideas(array $n, int $day): array
    {
        $has = $n['orders'] > 0;
        $avg = number_format($n['average'], 0);
        $weekend = in_array($day, [4, 5], true);
        $quietDay = $has && $n['quietest'] === $day;
        $make = fn (string $key, string $kind, string $title, string $subtitle, string $details, string $reason, array $more = [], bool $fits = false): array => [
            'key' => $key, 'kind' => $kind, 'title' => $title, 'subtitle' => $subtitle, 'details' => $details, 'reason' => $reason, 'fits' => $fits,
            'min_subtotal' => 0, 'min_items' => 0, 'percent' => null, 'max_cost' => 0, 'days' => null, 'first_order_only' => false, 'topics' => [], ...$more];

        $ideas = [
            $make('delivery', 'delivery', 'التوصيل علينا لين 15 ريال', 'لما تطلب بـ{min} ريال', 'لو توصيلك أكثر من 15، تدفع الزايد بس.',
                $has ? "متوسط الطلب {$avg} ريال. هذا يشجّعهم يكبّرون السلة." : 'التوصيل المجاني أكثر عرض يحرّك الناس.', ['min_subtotal' => 150, 'max_cost' => 15, 'topics' => ['delivery', 'occasion']]),
            $make('half', 'half_delivery', 'نص التوصيل علينا', 'من {min} ريال، لين 8 ريال', 'ندفع نص توصيلك لين 8 ريال.',
                $has ? "{$n['small']} من طلباتك أقل من 80 ريال. هذا يناسب اللي ما يوصل للتوصيل الكامل." : 'يناسب الطلبات المتوسطة.', ['min_subtotal' => 80, 'max_cost' => 8, 'topics' => ['delivery']], ! $weekend),
            $make('weekend', 'delivery', 'توصيل عزيمتك علينا', 'من {min} ريال، لين 19 ريال', 'للخميس والجمعة، من نفس المتجر.',
                'الخميس والجمعة وقت العزايم والطلبات الكبيرة.', ['min_subtotal' => 200, 'max_cost' => 19, 'days' => [4, 5], 'topics' => ['delivery', 'occasion']], $weekend),
            $make('four', 'cheapest', 'خذ 4، والأرخص علينا', 'من {min} ريال، لين 14 ريال', 'أضف 4 حبات أو أكثر، وننزّل سعر أرخص حبة لين 14 ريال.',
                $has ? "العميل ياخذ {$n['pieces']} حبة بالمتوسط. هذا يدفعه لأربع." : 'يزيد عدد الحبات في السلة.', ['min_subtotal' => 120, 'min_items' => 4, 'max_cost' => 14, 'topics' => ['occasion']]),
            $make('first', 'percent', 'أول طلب؟ خصم 10٪', 'من {min} ريال، لين 10 ريال', 'مرة وحدة للعميل الجديد.',
                'يساعد المتردد يجرّب أول مرة.', ['min_subtotal' => 60, 'percent' => 10, 'max_cost' => 10, 'first_order_only' => true, 'topics' => ['new']]),
            $make('five', 'fixed', 'خصم 5 ريال اليوم', 'لما تطلب بـ{min} ريال', 'ينخصم من سلتك لحاله.',
                $quietDay ? self::DAYS[$day].' أهدى يوم عندك في الطلبات.' : 'خصم صغير وواضح لأيام وسط الأسبوع.', ['min_subtotal' => 90, 'max_cost' => 5, 'days' => [$day], 'topics' => ['quiet']], $quietDay),
            $make('dinner', 'fixed', 'عشا العايلة أوفر 8 ريال', 'لما تطلب بـ{min} ريال', 'ينخصم من سلتك لحاله.',
                'يناسب طلبات العايلة وقت العشا.', ['min_subtotal' => 110, 'max_cost' => 8, 'topics' => ['occasion']], ! $weekend),
            $make('tomorrow', 'message', 'عندك مناسبة بكرة؟', 'احجز طلبك من الحين', 'اختر وقت التوصيل من السلة، والأسرة تتجهز لك بدري.',
                'بدون تكلفة. الحجز البدري يقلل التأخير.', ['topics' => ['occasion', 'free']], in_array($day, [2, 3, 4], true)),
            $make('support', 'message', 'أكلك من بيت مكاوي', 'كل طلب يدعم أسرة منتجة', 'أسر من مكة تطبخ لك في البيت.',
                'بدون تكلفة. يذكّر الناس ليش زاد مختلف.', ['topics' => ['free']]),
        ];
        if ($n['top']) {
            $ideas[] = $make('top', 'message', mb_substr('الأكثر طلباً: '.$n['top'], 0, 80), 'جرّبه اليوم', 'أكثر منتج انطلب في آخر 30 يوم.',
                'بدون تكلفة. الناس تثق باللي عليه طلب.', ['topics' => ['free']]);
        }
        if ($n['quiet_product']) {
            $ideas[] = $make('quiet', 'message', mb_substr('جربت '.$n['quiet_product'].'؟', 0, 80), mb_substr('من '.$n['quiet_store'], 0, 120), 'منتج يستاهل تجربه.',
                'بدون تكلفة. هذا المنتج ما انطلب في آخر 30 يوم.', ['topics' => ['free']]);
        }

        return $ideas;
    }
}
