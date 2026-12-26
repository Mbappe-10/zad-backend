<?php

namespace App\Services\Marketers;

use App\Models\Marketer;
use App\Models\MarketerSetting;
use App\Models\MarketOffer;
use App\Services\Market\MarketOfferService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Today's ready post and the reminder's words. Only real products and real numbers. */
class MarketerContentService
{
    private const APP = 'https://zad-sync-sa.onrender.com';

    public function __construct(private readonly MarketerLedger $ledger, private readonly MarketOfferService $offers) {}

    public static function link(string $code): string
    {
        return self::APP.'/?coupon='.rawurlencode($code);
    }

    /** @return array{title: string, text: string, link: string, image: ?string, product: ?string} */
    public function today(Marketer $marketer): array
    {
        $t = $marketer->agreed();
        $code = (string) $marketer->coupon_code;
        $day = (int) now(MarketerLedger::ZONE)->format('z');
        $deal = 'كوبون '.$code.' يعطيكم خصم '.MarketerLedger::money($t['discount_percent']).'٪ من '.MarketerLedger::money($t['min_subtotal']).' ريال وفوق، لين '.MarketerLedger::money($t['discount_cap']).' ريال.';
        $posts = [
            ['عشاك الليلة من بيت مكاوي', "جوعانين؟ اطلبوا أكل بيتي من أسر مكة في زاد سينك.\n{$deal}"],
            ['حلا القهوة وصل', "حلا بيتي مع القهوة، وتدعمون أسرة منتجة.\n{$deal}"],
            ['عندكم مناسبة؟', "عندكم مناسبة؟ أسر مكة تطبخ لكم.\n{$deal}"],
            ['أكل بيتي بدون تعب', "ما لكم خلق تطبخون اليوم؟ أسر مكة طابخة.\n{$deal}"],
        ];
        // A running delivery offer is worth telling; it is read live, so an ended one is never promised.
        $delivery = $this->offers->live()->first(fn (MarketOffer $o): bool => $o->kind === 'delivery');
        if ($delivery !== null) {
            $posts[] = [$delivery->title, 'اطلبوا بـ'.MarketerLedger::money((float) $delivery->min_subtotal).' ريال من نفس المتجر، ونتحمل توصيلكم لين '
                .MarketerLedger::money((float) $delivery->max_cost)." ريال.\nادخلوا من رابطي. كوبوني {$code}"];
        }
        [$title, $text] = $posts[($day + $marketer->id) % count($posts)];

        $products = DB::table('products as p')->join('stores as s', 's.id', '=', 'p.store_id')
            ->where('p.status', 'active')->where('p.is_available', true)->whereNull('p.deleted_at')->whereNotNull('p.primary_image_url')
            ->where('s.status', 'active')->whereNull('s.deleted_at')->whereNotNull('s.productive_family_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('partner_accounts as a')->whereColumn('a.productive_family_id', 's.productive_family_id'))
            ->orderBy('p.id')->limit(200)->get(['p.name_ar', 'p.primary_image_url']);
        $product = $products->isEmpty() ? null : $products[($day * 7 + $marketer->id) % $products->count()];

        return ['title' => $title, 'text' => $text."\n(إعلان بعمولة)\n".self::link($code), 'link' => self::link($code),
            'image' => $product?->primary_image_url, 'product' => $product?->name_ar];
    }

    /** The one reminder that fits now, or null. At most one a day, never outside 10:00–21:00. */
    public function reminder(Marketer $marketer, CarbonImmutable $now): ?array
    {
        $s = MarketerSetting::current();
        if (! $s->messages_enabled || ! $s->enabled || $marketer->status !== 'active' || $marketer->coupon_code === null || ! $marketer->coupon_on
            || $marketer->message_frequency === 'off' || $marketer->unanswered >= 3 || $now->hour < 10 || $now->hour >= 21) {
            return null;
        }
        $gap = $marketer->message_frequency === 'every3' ? 3 : 1;
        $last = $marketer->last_message_at?->toImmutable()->timezone(MarketerLedger::ZONE)->startOfDay();
        if ($last !== null && $last->addDays($gap)->gt($now->startOfDay())) {
            return null;
        }
        $lines = $this->ledger->lines($marketer);
        $summary = $this->ledger->summary($marketer, $lines);
        $next = collect($s->goals)->sortBy('orders')->first(fn (array $g): bool => (int) $g['orders'] > $summary['month_delivered']);
        $left = $next === null ? null : (int) $next['orders'] - $summary['month_delivered'];
        $weekFrom = $now->startOfDay()->subDays(6)->toDateTimeString();
        $week = $lines->filter(fn (array $l): bool => $l['state'] === 'delivered' && (string) $l['at'] >= $weekFrom);

        $kind = match (true) {
            $marketer->last_seen_at !== null && $marketer->last_seen_at->lt($now->subDays(3)) => 'back',
            $left !== null && $left <= 2 => 'near',
            $now->dayOfWeek === 6 && $week->isNotEmpty() => 'week',
            $now->dayOfWeek === 4 => 'weekend',
            $now->dayOfWeek === 2 => 'evening',
            default => 'task',
        };
        // Dinner and weekend reminders wait for the afternoon.
        if (in_array($kind, ['evening', 'weekend'], true) && $now->hour < 17) {
            return null;
        }
        $orders = fn (int $n): string => $n === 1 ? 'طلب واحد' : ($n === 2 ? 'طلبين' : $n.($n < 11 ? ' طلبات' : ' طلب'));
        $text = strtr((string) ($s->messages[$kind] ?? MarketerSetting::MESSAGES[$kind]), [
            '{الاسم}' => explode(' ', trim($marketer->name))[0], '{الكوبون}' => $marketer->coupon_code, '{الباقي}' => $left === null ? '' : $orders($left),
            '{المكافأة}' => $next === null ? '' : MarketerLedger::money((float) $next['amount']).' ريال', '{طلبات الأسبوع}' => $orders($week->count()),
            '{عمولة الأسبوع}' => MarketerLedger::money((float) $week->sum('amount')).' ريال']);

        return ['kind' => $kind, 'text' => $text];
    }
}
