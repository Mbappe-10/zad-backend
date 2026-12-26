<?php

namespace App\Services\Company;

use App\Services\App\ZadAi\ZadAiLanguage;
use Illuminate\Support\Facades\DB;

/** Looks at the numbers for what needs the owner. It suggests; approving only records the decision. */
class CompanyWatch
{
    public function __construct(private readonly CompanyNumbers $n) {}

    /** @return list<array{key: string, department: string, severity: string, title: string, detail: string, action: string, url: string, facts: list<string>}> */
    public function look(): array
    {
        $now = now(ZadAiLanguage::TZ);
        $day = $now->toDateString();
        $week = $now->format('o-W');
        $last7 = ['from' => $now->copy()->subDays(6)->startOfDay(), 'to' => $now->copy()->endOfDay()];
        $before = ['from' => $now->copy()->subDays(13)->startOfDay(), 'to' => $now->copy()->subDays(7)->endOfDay()];
        $found = [];
        $add = function (string $key, string $department, string $severity, string $title, string $detail, string $action, string $url, array $facts = []) use (&$found): void {
            $found[] = compact('key', 'department', 'severity', 'title', 'detail', 'action', 'url', 'facts');
        };

        $late = $this->n->waiting();
        if ($late->isNotEmpty()) {
            $first = $late->first();
            $add("late:{$day}", 'operations', 'high', CompanyBrain::orders($late->count()).' ما ردت عليها الأسرة', "الأطول ينتظر من ".CompanyBrain::minutes($first->created_at)." عند {$first->store}.",
                "اتصل على {$first->store} الآن", '/orders', $late->take(20)->map(fn ($o): string => "{$o->number} · {$o->store}")->all());
        }
        $ready = $this->n->withoutDriver();
        if ($ready->isNotEmpty()) {
            $first = $ready->first();
            $add("driver:{$day}", 'operations', 'high', CompanyBrain::orders($ready->count()).' جاهز بدون مندوب', 'ينتظر من '.CompanyBrain::minutes($first->ready_at ?? $first->updated_at)." عند {$first->store}.",
                'كلّم أقرب مندوب متاح', '/orders', $ready->take(20)->map(fn ($o): string => "{$o->number} · {$o->store}")->all());
        }
        // A percentage of three orders says nothing: ten paid orders at least.
        $c = $this->n->cancelled($last7);
        $b = $this->n->cancelled($before);
        if ($c['all'] >= 10 && $c['percent'] >= 10 && $c['percent'] > $b['percent']) {
            $add("cancel:{$week}", 'strategy', 'medium', "الإلغاء {$c['percent']}٪ آخر 7 أيام", $b['all'] >= 10 ? "السبع اللي قبلها كان {$b['percent']}٪." : 'الأسبوع اللي قبله طلباته قليلة، فما ينقارن.',
                'راجع الطلبات الملغية وشوف السبب اللي يتكرر', '/orders', $c['rows']->map(fn ($o): string => "{$o->number} · {$o->store}")->all());
        }
        $u = $this->n->unfinishedPayments($last7);
        if ($u['orders'] >= 5) {
            $add("unpaid:{$week}", 'finance', 'medium', "{$u['orders']} وصلوا الدفع وما دفعوا آخر 7 أيام", 'قيمتها '.CompanyBrain::riyals($u['total']).'.',
                'جرّب الدفع بنفسك من جوال ثاني، وشوف وين يوقف', '/payments');
        }
        $t = $this->n->openTickets();
        if ($t['old'] > 0) {
            $add("support:{$day}", 'operations', 'high', "{$t['old']} تذكرة دعم لها أكثر من يوم", "المفتوح كله {$t['open']}.", 'رد على الأقدم أول', '/support');
        }
        $p = $this->n->pendingPayouts();
        if ($p['count'] > 0) {
            $add("payouts:{$day}", 'finance', 'medium', "{$p['count']} طلب سحب ينتظرك", 'بقيمة '.CompanyBrain::riyals($p['total']).'.', 'راجعها من التسويات', '/settlements');
        }
        foreach ($this->n->endingCoupons()->take(3) as $coupon) {
            $add('coupon:'.$coupon['code'].':'.$coupon['ends'], 'marketing', 'low', "كوبون {$coupon['code']} ينتهي {$coupon['ends']}", 'لو شغال معك، مدده. لو لا، خله ينتهي.', 'قرر: تمديد أو ينتهي', '/admin/coupons-offers');
        }
        $sales = $this->n->sales($last7);
        $old = $this->n->sales($before);
        if ($old['orders'] >= 10 && $sales['orders'] <= $old['orders'] * 0.7) {
            $add("drop:{$week}", 'strategy', 'high', 'الطلبات نزلت من '.$old['orders'].' إلى '.$sales['orders'], 'مقارنة آخر 7 أيام باللي قبلها.', 'شغّل عرض من «عروض السوق»، وتأكد إن الأسر فاتحة', '/admin/market-offers');
        }

        $rank = ['high' => 0, 'medium' => 1, 'low' => 2];
        usort($found, fn (array $x, array $y): int => $rank[$x['severity']] <=> $rank[$y['severity']]);

        return $found;
    }

    /** Stores what it sees. A decided one stays decided; one that is over closes by itself. */
    public function record(): int
    {
        $found = $this->look();
        foreach ($found as $f) {
            $row = [...$f, 'facts' => json_encode($f['facts'], JSON_UNESCAPED_UNICODE), 'updated_at' => now()];
            $updated = DB::table('company_findings')->where('key', $f['key'])->whereIn('status', ['open', 'done'])->whereNull('decided_at')->update([...$row, 'status' => 'open']);
            if (! $updated) {
                DB::table('company_findings')->insertOrIgnore([...$row, 'status' => 'open', 'created_at' => now()]);
            }
        }
        DB::table('company_findings')->where('status', 'open')->whereNotIn('key', array_column($found, 'key'))->update(['status' => 'done', 'updated_at' => now()]);

        return count($found);
    }
}
