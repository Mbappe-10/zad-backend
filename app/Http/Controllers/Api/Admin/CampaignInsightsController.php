<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\LaunchCampaign;
use App\Services\CampaignInsightsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CampaignInsightsController extends Controller
{
    public function __construct(private readonly CampaignInsightsService $insights)
    {
    }

    public function platforms(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        return response()->json(['data' => $this->insights->platforms($from, $to)]);
    }

    public function report(Request $request, LaunchCampaign $campaign): JsonResponse
    {
        [$from, $to] = $this->range($request, $campaign);

        return response()->json(['data' => $this->insights->report($campaign, $from, $to)]);
    }

    /** Daily numbers typed in from a platform that is not connected yet (Snap, Meta, Google). */
    public function storeStats(Request $request, LaunchCampaign $campaign): JsonResponse
    {
        $data = $request->validate([
            'stat_date' => ['required', 'date', 'before_or_equal:today'],
            'impressions' => ['nullable', 'integer', 'min:0'],
            'reach' => ['nullable', 'integer', 'min:0'],
            'clicks' => ['nullable', 'integer', 'min:0'],
            'spend' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'video_views' => ['nullable', 'integer', 'min:0'],
            'video_completions' => ['nullable', 'integer', 'min:0'],
            'avg_watch_seconds' => ['nullable', 'numeric', 'min:0', 'max:3600'],
        ]);
        $this->insights->upsertStats($campaign, (string) $data['stat_date'], $data, 'manual');

        return response()->json(['message' => 'تم حفظ أرقام اليوم.']);
    }

    /** @return array{0: string, 1: string} */
    private function range(Request $request, ?LaunchCampaign $campaign = null): array
    {
        $data = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);
        $defaultFrom = $campaign?->created_at && $campaign->created_at->gt(now()->subDays(29))
            ? $campaign->created_at->toDateString()
            : now()->subDays(29)->toDateString();

        return [$data['date_from'] ?? $defaultFrom, $data['date_to'] ?? now()->toDateString()];
    }
}
