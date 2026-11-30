<?php

namespace App\Console\Commands;

use App\Models\LaunchCampaign;
use App\Services\CampaignInsightsService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Pulls daily spend, impressions, clicks and video numbers for every TikTok
 * campaign into the campaign analytics page. Runs only when the TikTok Marketing
 * API token and advertiser id are set in the server environment.
 */
class SyncTikTokAdStats extends Command
{
    protected $signature = 'zad:sync-tiktok-ads {--days=7}';

    protected $description = 'Pull daily TikTok campaign numbers into campaign analytics';

    public function handle(CampaignInsightsService $insights): int
    {
        $token = (string) config('services.tiktok_ads.token');
        $advertiser = (string) config('services.tiktok_ads.advertiser_id');

        if ($token === '' || $advertiser === '') {
            $this->info('TikTok ads are not connected (TIKTOK_ADS_TOKEN / TIKTOK_ADVERTISER_ID).');

            return self::SUCCESS;
        }

        $days = max(1, min(30, (int) $this->option('days')));
        $response = Http::withHeaders(['Access-Token' => $token])
            ->timeout(30)
            ->get('https://business-api.tiktok.com/open_api/v1.3/report/integrated/get/', [
                'advertiser_id' => $advertiser,
                'report_type' => 'BASIC',
                'data_level' => 'AUCTION_CAMPAIGN',
                'dimensions' => json_encode(['campaign_id', 'stat_time_day']),
                'metrics' => json_encode(['campaign_name', 'spend', 'impressions', 'reach', 'clicks', 'video_play_actions', 'video_views_p100', 'average_video_play']),
                'start_date' => now()->subDays($days - 1)->toDateString(),
                'end_date' => now()->toDateString(),
                'page_size' => 1000,
            ]);

        if (! $response->ok() || (int) $response->json('code') !== 0) {
            $this->error('TikTok report failed: '.Str::limit((string) $response->json('message', $response->body()), 200));

            return self::FAILURE;
        }

        $rows = 0;
        foreach ((array) $response->json('data.list', []) as $row) {
            $externalId = (string) data_get($row, 'dimensions.campaign_id');
            $day = substr((string) data_get($row, 'dimensions.stat_time_day'), 0, 10);
            if ($externalId === '' || $day === '') {
                continue;
            }
            $metrics = (array) data_get($row, 'metrics', []);
            $campaign = LaunchCampaign::query()->firstOrCreate(
                ['external_campaign_id' => $externalId, 'platform' => 'tiktok'],
                [
                    'name' => Str::limit((string) ($metrics['campaign_name'] ?? 'TikTok '.$externalId), 250, ''),
                    'code' => 'tt-'.$externalId,
                    'tracking_code' => 'tt-'.Str::lower(Str::random(12)),
                    'status' => 'active',
                ],
            );
            $insights->upsertStats($campaign, $day, [
                'spend' => (float) ($metrics['spend'] ?? 0),
                'impressions' => (int) ($metrics['impressions'] ?? 0),
                'reach' => (int) ($metrics['reach'] ?? 0),
                'clicks' => (int) ($metrics['clicks'] ?? 0),
                'video_views' => (int) ($metrics['video_play_actions'] ?? 0),
                'video_completions' => (int) ($metrics['video_views_p100'] ?? 0),
                'avg_watch_seconds' => (float) ($metrics['average_video_play'] ?? 0),
            ], 'tiktok_api');
            $rows++;
        }

        $this->info("TikTok days synced: {$rows}");

        return self::SUCCESS;
    }
}
