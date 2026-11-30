<?php

namespace App\Services;

use App\Models\LaunchCampaign;
use App\Support\AdPlatform;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Campaign analytics across ad platforms (TikTok, Snapchat, Meta, Google) and the
 * social bio link: what each campaign brought (visits → sign-ups → merchants →
 * orders), what the platform reported (spend, impressions…), and a plain-language
 * reading of the risks, goals and next steps worked out from those numbers.
 */
class CampaignInsightsService
{
    /** @return array<string, mixed> */
    public function platforms(string $from, string $to): array
    {
        $events = $this->eventRows($from, $to);
        $orders = $this->orderRows($from, $to);
        $stats = $this->statRows($from, $to);
        $campaigns = LaunchCampaign::query()->get(['id', 'name', 'code', 'platform', 'status', 'external_campaign_id', 'created_at'])->keyBy('id');

        $platforms = [];
        foreach (AdPlatform::PLATFORMS as $platform) {
            $platforms[$platform] = $this->emptyMetrics() + ['platform' => $platform, 'campaigns' => []];
        }

        $byCampaign = [];
        $add = function (string $platform, ?int $campaignId, array $values) use (&$platforms, &$byCampaign): void {
            foreach ($values as $key => $value) {
                $platforms[$platform][$key] += $value;
            }
            if ($campaignId !== null) {
                $byCampaign[$campaignId] ??= $this->emptyMetrics() + ['platform' => $platform];
                foreach ($values as $key => $value) {
                    $byCampaign[$campaignId][$key] += $value;
                }
            }
        };

        foreach ($events as $row) {
            $platform = $this->platformOf($row->source, $campaigns[$row->campaign_id ?? 0]->platform ?? null);
            $add($platform, $row->campaign_id ? (int) $row->campaign_id : null, [
                'visitors' => (int) $row->visitors,
                'visits' => (int) $row->visits,
                'signups' => (int) $row->signups,
                'merchants' => (int) $row->merchants,
            ]);
        }
        foreach ($orders as $row) {
            $platform = $this->platformOf($row->source, $campaigns[$row->campaign_id ?? 0]->platform ?? null);
            $add($platform, $row->campaign_id ? (int) $row->campaign_id : null, [
                'orders' => (int) $row->orders,
                'gmv' => (float) $row->gmv,
            ]);
        }
        foreach ($stats as $row) {
            $campaign = $campaigns[$row->campaign_id] ?? null;
            $platform = $campaign?->platform && in_array($campaign->platform, AdPlatform::PLATFORMS, true) ? $campaign->platform : 'other';
            $add($platform, (int) $row->campaign_id, [
                'impressions' => (int) $row->impressions,
                'clicks' => (int) $row->clicks,
                'spend' => (float) $row->spend,
            ]);
        }

        // Campaigns opened under a platform show even before their first visit.
        foreach ($campaigns as $campaign) {
            if ($campaign->platform && ! isset($byCampaign[$campaign->id]) && in_array($campaign->platform, AdPlatform::PLATFORMS, true)) {
                $byCampaign[$campaign->id] = $this->emptyMetrics() + ['platform' => $campaign->platform];
            }
        }

        foreach ($byCampaign as $campaignId => $metrics) {
            $campaign = $campaigns[$campaignId] ?? null;
            if ($campaign === null) {
                continue;
            }
            $platforms[$metrics['platform']]['campaigns'][] = $this->finish($metrics) + [
                'id' => $campaign->id,
                'name' => $campaign->name,
                'code' => $campaign->code,
                'status' => $campaign->status,
                'created_at' => $campaign->created_at?->toIso8601String(),
            ];
        }

        foreach ($platforms as $key => $platform) {
            $list = $platform['campaigns'];
            usort($list, fn (array $a, array $b): int => [$b['visitors'], $b['id']] <=> [$a['visitors'], $a['id']]);
            $platforms[$key] = $this->finish($platform);
            $platforms[$key]['campaigns'] = $list;
        }

        return [
            'date_from' => $from,
            'date_to' => $to,
            'platforms' => array_values($platforms),
            'totals' => $this->finish(array_reduce(
                $platforms,
                function (array $sum, array $p): array {
                    foreach (array_keys($this->emptyMetrics()) as $key) {
                        $sum[$key] += $p[$key];
                    }

                    return $sum;
                },
                $this->emptyMetrics(),
            )),
        ];
    }

    /** @return array<string, mixed> */
    public function report(LaunchCampaign $campaign, string $from, string $to): array
    {
        $events = DB::table('launch_events')
            ->where('campaign_id', $campaign->id)
            ->whereDate('occurred_at', '>=', $from)
            ->whereDate('occurred_at', '<=', $to);

        $daily = (clone $events)
            ->selectRaw('DATE(occurred_at) AS day')
            ->selectRaw("COUNT(DISTINCT CASE WHEN event_type = 'visit' THEN visitor_hash END) AS visitors")
            ->selectRaw("COUNT(DISTINCT CASE WHEN event_type = 'signup' THEN user_id END) AS signups")
            ->groupByRaw('DATE(occurred_at)')
            ->orderBy('day')
            ->get()
            ->keyBy(fn (object $row): string => (string) $row->day);

        $funnel = (clone $events)
            ->selectRaw("COUNT(DISTINCT CASE WHEN event_type = 'visit' THEN visitor_hash END) AS visitors")
            ->selectRaw("COUNT(CASE WHEN event_type = 'visit' THEN 1 END) AS visits")
            ->selectRaw("COUNT(DISTINCT CASE WHEN event_type IN ('store_view', 'product_view') THEN visitor_hash END) AS browsers")
            ->selectRaw("COUNT(DISTINCT CASE WHEN event_type = 'add_to_cart' THEN visitor_hash END) AS carts")
            ->selectRaw("COUNT(DISTINCT CASE WHEN event_type = 'checkout' THEN visitor_hash END) AS checkouts")
            ->selectRaw("COUNT(DISTINCT CASE WHEN event_type = 'signup' THEN user_id END) AS signups")
            ->first();

        $signups = DB::table('launch_events as event')
            ->join('users', 'users.id', '=', 'event.user_id')
            ->leftJoin('app_profiles as profile', 'profile.user_id', '=', 'users.id')
            ->leftJoin('productive_families as family', 'family.id', '=', 'profile.productive_family_id')
            ->where('event.campaign_id', $campaign->id)
            ->where('event.event_type', 'signup')
            ->whereDate('event.occurred_at', '>=', $from)
            ->whereDate('event.occurred_at', '<=', $to)
            ->orderByDesc('event.occurred_at')
            ->limit(100)
            ->get([
                'users.id as user_id',
                'users.name as name',
                'family.id as family_id',
                'family.owner_name as family_name',
                'family.status as family_status',
                'event.occurred_at as joined_at',
            ])
            ->unique('user_id')
            ->values()
            ->map(fn (object $row): array => [
                'user_id' => (int) $row->user_id,
                'name' => $row->family_name ?: $row->name,
                'is_merchant' => $row->family_id !== null,
                'family_status' => $row->family_status,
                'joined_at' => Carbon::parse($row->joined_at)->toIso8601String(),
            ])
            ->all();

        $orders = $this->orderRows($from, $to, $campaign->id)->first();
        $stats = DB::table('launch_campaign_ad_stats')
            ->where('campaign_id', $campaign->id)
            ->whereBetween('stat_date', [$from, $to])
            ->orderBy('stat_date')
            ->get();

        $ad = [
            'connected' => $stats->isNotEmpty(),
            'impressions' => (int) $stats->sum('impressions'),
            'reach' => (int) $stats->max('reach'),
            'clicks' => (int) $stats->sum('clicks'),
            'spend' => round((float) $stats->sum('spend'), 2),
            'video_views' => (int) $stats->sum('video_views'),
            'video_completions' => (int) $stats->sum('video_completions'),
            'avg_watch_seconds' => $stats->sum('video_views') > 0
                ? round($stats->sum(fn (object $s): float => (float) $s->avg_watch_seconds * (int) $s->video_views) / max(1, (int) $stats->sum('video_views')), 2)
                : 0.0,
            'last_synced_at' => $stats->max('updated_at'),
        ];

        $merchants = count(array_filter($signups, fn (array $s): bool => $s['is_merchant']));
        $metrics = $this->finish([
            ...$this->emptyMetrics(),
            'visitors' => (int) ($funnel->visitors ?? 0),
            'visits' => (int) ($funnel->visits ?? 0),
            'signups' => (int) ($funnel->signups ?? 0),
            'merchants' => $merchants,
            'orders' => (int) ($orders->orders ?? 0),
            'gmv' => (float) ($orders->gmv ?? 0),
            'impressions' => $ad['impressions'],
            'clicks' => $ad['clicks'],
            'spend' => $ad['spend'],
        ]);

        $series = [];
        $statsByDay = $stats->keyBy(fn (object $s): string => (string) $s->stat_date);
        for ($day = Carbon::parse($from); $day->lte(Carbon::parse($to)); $day->addDay()) {
            $key = $day->toDateString();
            $series[] = [
                'date' => $key,
                'visitors' => (int) ($daily[$key]->visitors ?? 0),
                'signups' => (int) ($daily[$key]->signups ?? 0),
                'clicks' => (int) ($statsByDay[$key]->clicks ?? 0),
                'spend' => round((float) ($statsByDay[$key]->spend ?? 0), 2),
            ];
        }

        return [
            'campaign' => [
                'id' => $campaign->id,
                'name' => $campaign->name,
                'code' => $campaign->code,
                'platform' => $campaign->platform ?: 'other',
                'status' => $campaign->status,
                'external_campaign_id' => $campaign->external_campaign_id,
                'created_at' => $campaign->created_at?->toIso8601String(),
            ],
            'metrics' => $metrics,
            'ad' => $ad,
            'funnel' => [
                ['step' => 'impressions', 'value' => $ad['impressions']],
                ['step' => 'clicks', 'value' => $ad['clicks']],
                ['step' => 'visitors', 'value' => (int) ($funnel->visitors ?? 0)],
                ['step' => 'browsers', 'value' => (int) ($funnel->browsers ?? 0)],
                ['step' => 'signups', 'value' => (int) ($funnel->signups ?? 0)],
                ['step' => 'merchants', 'value' => $merchants],
                ['step' => 'orders', 'value' => (int) ($orders->orders ?? 0)],
            ],
            'series' => $series,
            'signups' => $signups,
            'analysis' => $this->analyse($metrics, $ad, $series),
        ];
    }

    /**
     * Rules over the real numbers only: nothing is guessed when a number is missing.
     *
     * @return array{risks: array<int, array<string, string>>, strengths: array<int, string>, goals: array<int, array<string, string>>, plan: array<int, string>}
     */
    public function analyse(array $m, array $ad, array $series): array
    {
        $risks = [];
        $strengths = [];
        $goals = [];
        $plan = [];
        $ctr = $ad['impressions'] > 0 ? $ad['clicks'] / $ad['impressions'] * 100 : null;
        $completion = $ad['video_views'] > 0 ? $ad['video_completions'] / $ad['video_views'] * 100 : null;
        $landing = $ad['clicks'] > 0 ? $m['visitors'] / $ad['clicks'] * 100 : null;
        $signupRate = $m['visitors'] > 0 ? $m['signups'] / $m['visitors'] * 100 : null;

        if (! $ad['connected']) {
            $risks[] = ['level' => 'info', 'title' => 'أرقام المنصة مو مربوطة', 'detail' => 'الصرف والظهور والضغطات ما وصلت لهذي الحملة، فالتحليل مبني على زيارات موقعك بس.'];
            $plan[] = 'اربط رقم الحملة في المنصة بهذي الحملة عشان يوصل الصرف والظهور تلقائياً.';
        }

        if ($ad['avg_watch_seconds'] > 0 && $ad['avg_watch_seconds'] < 3) {
            $risks[] = ['level' => 'high', 'title' => 'الناس تقلّب بسرعة', 'detail' => 'متوسط المشاهدة '.$ad['avg_watch_seconds'].' ثانية: أول ثانيتين ما توقّف المشاهد.'];
            $goals[] = ['metric' => 'متوسط المشاهدة', 'now' => $ad['avg_watch_seconds'].' ث', 'target' => '5 ث'];
            $plan[] = 'بدّل أول ثانيتين في المقطع بلقطة تشد (نتيجة أو حركة)، والشعار يروح للنهاية.';
        } elseif ($ad['avg_watch_seconds'] >= 5) {
            $strengths[] = 'المقطع يمسك المشاهد: متوسط المشاهدة '.$ad['avg_watch_seconds'].' ثانية.';
        }

        if ($completion !== null && $ad['video_views'] >= 500 && $completion < 1) {
            $risks[] = ['level' => 'medium', 'title' => 'قليل يكمّل المقطع', 'detail' => 'اللي كمّلوه '.round($completion, 2).'٪ بس، فالعرض والسعر في آخره ما يوصلون.'];
            $plan[] = 'قصّر المقطع أو قدّم العرض («متجرك مجاني») للثواني الأولى.';
        }

        if ($ctr !== null && $ad['impressions'] >= 1000) {
            if ($ctr < 1) {
                $risks[] = ['level' => 'high', 'title' => 'نسبة الضغط ضعيفة', 'detail' => 'من كل 100 شافوا الإعلان ضغط '.round($ctr, 2).' بس.'];
                $goals[] = ['metric' => 'نسبة الضغط', 'now' => round($ctr, 2).'٪', 'target' => '1.5٪'];
                $plan[] = 'وضّح الدعوة في المقطع والنص: «افتح متجرك مجاناً… الرابط تحت».';
            } elseif ($ctr >= 1.5) {
                $strengths[] = 'نسبة الضغط ممتازة: '.round($ctr, 2).'٪.';
            }
        }

        if ($landing !== null && $ad['clicks'] >= 20 && $landing < 60) {
            $risks[] = ['level' => 'medium', 'title' => 'ناس تضغط وما توصل', 'detail' => 'وصل الموقع '.round($landing).'٪ من اللي ضغطوا: غالباً الصفحة بطيئة أو الرابط ناقص.'];
            $plan[] = 'تأكد إن رابط الإعلان فيه source و campaign، وإن الصفحة تفتح بسرعة على الجوال.';
        }

        if ($m['visitors'] >= 20 && $m['signups'] === 0) {
            $risks[] = ['level' => 'high', 'title' => 'زوار بدون تسجيل', 'detail' => $m['visitors'].' زائر وصلوا وما سجّل أحد.'];
            $plan[] = 'وجّه الإعلان على صفحة «انضم كتاجر» مباشرة، واختصر خطوات التسجيل.';
        } elseif ($signupRate !== null && $m['signups'] > 0) {
            $strengths[] = 'سجّل '.$m['signups'].' من '.$m['visitors'].' زائر ('.round($signupRate, 1).'٪).';
        }
        if ($m['visitors'] > 0) {
            $goals[] = ['metric' => 'نسبة التسجيل من الزوار', 'now' => round($signupRate ?? 0, 1).'٪', 'target' => '5٪'];
        }

        if ($m['spend'] > 0) {
            if ($m['merchants'] > 0) {
                $cost = round($m['spend'] / $m['merchants'], 2);
                $strengths[] = 'كل تاجر جديد كلّف '.$cost.' ريال.';
                $goals[] = ['metric' => 'تكلفة التاجر الجديد', 'now' => $cost.' ر.س', 'target' => 'أقل من سعر شهر الكاشير (59.80)'];
            } elseif ($m['spend'] >= 20) {
                $risks[] = ['level' => 'high', 'title' => 'صرف بدون تجار', 'detail' => 'انصرف '.$m['spend'].' ريال وما سجّل تاجر من الحملة.'];
                $plan[] = 'وقّف أضعف مقطع وحوّل ميزانيته للمقطع اللي جاب أكثر زوار.';
            }
        }

        $lastActive = collect($series)->filter(fn (array $d): bool => $d['visitors'] > 0)->last();
        if (count($series) >= 3 && $lastActive === null) {
            $risks[] = ['level' => 'medium', 'title' => 'ما فيه زيارات', 'detail' => 'ما وصل أي زائر من هذي الحملة في الفترة المختارة.'];
        }
        $best = collect($series)->sortByDesc('visitors')->first();
        if ($best && $best['visitors'] > 0) {
            $strengths[] = 'أقوى يوم: '.$best['date'].' بـ '.$best['visitors'].' زائر.';
        }

        if ($plan === []) {
            $plan[] = 'الحملة ماشية صح: ارفع الميزانية تدريجياً (20٪ كل يومين) وراقب تكلفة التاجر.';
        }

        $order = ['high' => 0, 'medium' => 1, 'info' => 2];
        usort($risks, fn (array $a, array $b): int => $order[$a['level']] <=> $order[$b['level']]);

        return ['risks' => $risks, 'strengths' => $strengths, 'goals' => $goals, 'plan' => array_values(array_unique($plan))];
    }

    public function upsertStats(LaunchCampaign $campaign, string $date, array $values, string $origin = 'manual'): void
    {
        DB::table('launch_campaign_ad_stats')->upsert([[
            'campaign_id' => $campaign->id,
            'stat_date' => $date,
            'impressions' => (int) ($values['impressions'] ?? 0),
            'reach' => (int) ($values['reach'] ?? 0),
            'clicks' => (int) ($values['clicks'] ?? 0),
            'spend' => round((float) ($values['spend'] ?? 0), 2),
            'video_views' => (int) ($values['video_views'] ?? 0),
            'video_completions' => (int) ($values['video_completions'] ?? 0),
            'avg_watch_seconds' => round((float) ($values['avg_watch_seconds'] ?? 0), 2),
            'origin' => $origin,
            'created_at' => now(),
            'updated_at' => now(),
        ]], ['campaign_id', 'stat_date'], ['impressions', 'reach', 'clicks', 'spend', 'video_views', 'video_completions', 'avg_watch_seconds', 'origin', 'updated_at']);
    }

    private function platformOf(?string $source, ?string $campaignPlatform): string
    {
        if ($campaignPlatform && in_array($campaignPlatform, AdPlatform::PLATFORMS, true)) {
            return $campaignPlatform;
        }

        return AdPlatform::fromSource($source);
    }

    private function eventRows(string $from, string $to)
    {
        $merchantUsers = DB::table('app_profiles')->whereNotNull('productive_family_id')->select('user_id');

        return DB::table('launch_events')
            ->whereDate('occurred_at', '>=', $from)
            ->whereDate('occurred_at', '<=', $to)
            ->select(['source', 'campaign_id'])
            ->selectRaw("COUNT(DISTINCT CASE WHEN event_type = 'visit' THEN visitor_hash END) AS visitors")
            ->selectRaw("COUNT(CASE WHEN event_type = 'visit' THEN 1 END) AS visits")
            ->selectRaw("COUNT(DISTINCT CASE WHEN event_type = 'signup' THEN user_id END) AS signups")
            ->selectRaw("COUNT(DISTINCT CASE WHEN event_type = 'signup' AND user_id IN (".$merchantUsers->toSql().') THEN user_id END) AS merchants', $merchantUsers->getBindings())
            ->groupBy('source', 'campaign_id')
            ->get();
    }

    private function orderRows(string $from, string $to, ?int $campaignId = null)
    {
        return DB::table('launch_order_attributions as attribution')
            ->join('orders', 'orders.id', '=', 'attribution.order_id')
            ->whereNull('orders.deleted_at')
            ->where('orders.payment_status', 'paid')
            ->whereNotIn('orders.status', ['cancelled', 'rejected'])
            ->whereDate('attribution.attributed_at', '>=', $from)
            ->whereDate('attribution.attributed_at', '<=', $to)
            ->when($campaignId, fn ($q) => $q->where('attribution.last_campaign_id', $campaignId))
            ->selectRaw('attribution.last_source AS source, attribution.last_campaign_id AS campaign_id')
            ->selectRaw('COUNT(*) AS orders')
            ->selectRaw('COALESCE(SUM(orders.total), 0) AS gmv')
            ->groupBy('attribution.last_source', 'attribution.last_campaign_id')
            ->get();
    }

    private function statRows(string $from, string $to)
    {
        return DB::table('launch_campaign_ad_stats')
            ->whereBetween('stat_date', [$from, $to])
            ->select('campaign_id')
            ->selectRaw('SUM(impressions) AS impressions, SUM(clicks) AS clicks, SUM(spend) AS spend')
            ->groupBy('campaign_id')
            ->get();
    }

    /** @return array<string, int|float> */
    private function emptyMetrics(): array
    {
        return ['visitors' => 0, 'visits' => 0, 'signups' => 0, 'merchants' => 0, 'orders' => 0, 'gmv' => 0.0, 'impressions' => 0, 'clicks' => 0, 'spend' => 0.0];
    }

    /** Adds the ratios worked out from the counts. */
    private function finish(array $m): array
    {
        $m['gmv'] = round((float) $m['gmv'], 2);
        $m['spend'] = round((float) $m['spend'], 2);
        $m['ctr'] = $m['impressions'] > 0 ? round($m['clicks'] / $m['impressions'] * 100, 2) : null;
        $m['signup_rate'] = $m['visitors'] > 0 ? round($m['signups'] / $m['visitors'] * 100, 2) : null;
        $m['cost_per_visitor'] = $m['spend'] > 0 && $m['visitors'] > 0 ? round($m['spend'] / $m['visitors'], 2) : null;
        $m['cost_per_merchant'] = $m['spend'] > 0 && $m['merchants'] > 0 ? round($m['spend'] / $m['merchants'], 2) : null;

        return $m;
    }
}
