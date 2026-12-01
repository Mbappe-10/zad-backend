<?php

namespace Tests\Feature\Api;

use App\Models\LaunchCampaign;
use App\Models\User;
use App\Services\LaunchAttributionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CampaignInsightsTest extends TestCase
{
    use RefreshDatabase;

    public function test_ad_link_opens_its_campaign_under_the_platform_and_counts_the_signup(): void
    {
        $visit = $this->postJson('/api/v1/app/launch/track', [
            'event_id' => (string) Str::uuid(),
            'event_type' => 'visit',
            'source' => 'tiktok',
            'campaign' => 'cashier_pro',
            'medium' => 'paid',
        ])->assertCreated()->json('data');

        $campaign = LaunchCampaign::query()->where('code', 'cashier_pro')->firstOrFail();
        $this->assertSame('tiktok', $campaign->platform);
        $this->assertTrue((bool) $campaign->auto_created);

        $user = User::factory()->create();
        app(LaunchAttributionService::class)->claim($visit['session_token'], (int) $user->id);

        // A second visitor from Instagram lands under Meta.
        $this->postJson('/api/v1/app/launch/track', [
            'event_id' => (string) Str::uuid(),
            'event_type' => 'visit',
            'source' => 'instagram',
            'campaign' => 'sobo_drinks',
        ])->assertCreated();

        Sanctum::actingAs(User::factory()->create(['is_platform_owner' => true]));
        $platforms = collect($this->getJson('/api/admin/launch-analytics/platforms')
            ->assertOk()
            ->json('data.platforms'))->keyBy('platform');

        $this->assertSame(1, $platforms['tiktok']['visitors']);
        $this->assertSame(1, $platforms['tiktok']['signups']);
        $this->assertSame('cashier_pro', $platforms['tiktok']['campaigns'][0]['code']);
        $this->assertSame(1, $platforms['meta']['visitors']);

        $this->postJson('/api/admin/launch-analytics/campaigns/'.$campaign->id.'/ad-stats', [
            'stat_date' => now()->toDateString(),
            'impressions' => 6500,
            'clicks' => 40,
            'spend' => 25.5,
            'video_views' => 6400,
            'video_completions' => 10,
            'avg_watch_seconds' => 2.1,
        ])->assertOk();

        $report = $this->getJson('/api/admin/launch-analytics/campaigns/'.$campaign->id.'/report')
            ->assertOk()
            ->json('data');

        $this->assertSame(1, $report['metrics']['signups']);
        $this->assertSame(6500, $report['ad']['impressions']);
        $this->assertTrue($report['ad']['connected']);
        $titles = collect($report['analysis']['risks'])->pluck('title');
        $this->assertTrue($titles->contains('الناس تقلّب بسرعة'));
        $this->assertTrue($titles->contains('نسبة الضغط ضعيفة'));
        $this->assertNotEmpty($report['analysis']['plan']);
        $this->assertNotEmpty($report['analysis']['goals']);
        $this->assertSame($user->id, $report['signups'][0]['user_id']);
    }

    public function test_random_sources_never_open_campaigns(): void
    {
        $this->postJson('/api/v1/app/launch/track', [
            'event_id' => (string) Str::uuid(),
            'event_type' => 'visit',
            'source' => 'spam-site',
            'campaign' => 'junk',
        ])->assertCreated();

        $this->assertDatabaseCount('launch_campaigns', 0);
    }

    public function test_tiktok_numbers_sync_into_their_campaign(): void
    {
        config(['services.tiktok_ads.token' => 'test-token', 'services.tiktok_ads.advertiser_id' => '123']);
        Http::fake(['business-api.tiktok.com/*' => Http::response([
            'code' => 0,
            'data' => ['list' => [[
                'dimensions' => ['campaign_id' => '1883206763528209', 'stat_time_day' => now()->toDateString().' 00:00:00'],
                'metrics' => ['campaign_name' => 'Cashier Pro - Makkah', 'spend' => '8.40', 'impressions' => '6534', 'reach' => '5000', 'clicks' => '39', 'video_play_actions' => '6400', 'video_views_p100' => '12', 'average_video_play' => '2.10'],
            ]]],
        ])]);

        $this->assertSame(0, Artisan::call('zad:sync-tiktok-ads'));
        $campaign = LaunchCampaign::query()->where('external_campaign_id', '1883206763528209')->firstOrFail();
        $this->assertSame('tiktok', $campaign->platform);
        $this->assertDatabaseHas('launch_campaign_ad_stats', ['campaign_id' => $campaign->id, 'impressions' => 6534, 'clicks' => 39]);

        // Running again updates the same day instead of adding a row.
        Artisan::call('zad:sync-tiktok-ads');
        $this->assertDatabaseCount('launch_campaign_ad_stats', 1);
    }
}
