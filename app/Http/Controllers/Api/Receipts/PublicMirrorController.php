<?php

namespace App\Http\Controllers\Api\Receipts;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Services\App\CashierMirrorService;
use App\Services\App\CashierPagerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** «شاشتك في جوالك» for the customer: the page behind the counter sticker. */
class PublicMirrorController extends Controller
{
    public function __construct(private readonly CashierMirrorService $mirror) {}

    private function station(string $token): object
    {
        abort_unless($this->mirror->ready(), 404);
        $station = $this->mirror->stationByToken($token);
        abort_unless($station, 404, 'هذا الملصق ما عاد يشتغل.');

        return $station;
    }

    public function show(string $token): Response
    {
        $station = $this->station($token);
        $store = Store::query()->findOrFail($station->store_id);
        $pager = app(CashierPagerService::class);

        return response()->view('mirror.show', [
            'token' => $token,
            'storeName' => (string) $store->name_ar,
            'stationName' => (string) $station->name,
            'logo' => $pager->storeLogo($store),
            'tone' => $pager->tone($store),
            // Partner shops keep the page as it was.
            'orderEnds' => ! \App\Services\App\CashierReviewService::partnerShop($store),
            'review' => app(\App\Services\App\CashierReviewService::class)->page($store),
        ])->header('X-Robots-Tag', 'noindex')->header('Cache-Control', 'no-store');
    }

    public function join(Request $request, string $token): JsonResponse
    {
        $data = $request->validate(['key' => ['required', 'string', 'min:24', 'max:80', 'alpha_dash'], 'mine' => ['sometimes', 'boolean']]);

        return response()->json(['data' => $this->mirror->join($this->station($token), $data['key'], (bool) ($data['mine'] ?? false))]);
    }

    public function state(Request $request, string $token): JsonResponse
    {
        $key = $request->validate(['key' => ['required', 'string', 'min:24', 'max:80', 'alpha_dash']])['key'];

        return response()->json(['data' => $this->mirror->state($this->station($token), $key)])->header('Cache-Control', 'no-store');
    }
}
