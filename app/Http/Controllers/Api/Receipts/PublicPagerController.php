<?php

namespace App\Http\Controllers\Api\Receipts;

use App\Http\Controllers\Controller;
use App\Models\SaleReceipt;
use App\Models\Store;
use App\Services\App\CashierGrowthService;
use App\Services\App\CashierPagerService;
use App\Services\App\CashierReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/** Customer-facing pages: follow your order (pager), your loyalty card, and joining a store's loyalty. */
class PublicPagerController extends Controller
{
    public function __construct(private readonly CashierPagerService $pager, private readonly CashierGrowthService $growth) {}

    private function receipt(string $token): SaleReceipt
    {
        $r = SaleReceipt::query()->where('public_token', $token)->firstOrFail();
        abort_if($r->order_no === null, 404);

        return $r;
    }

    public function order(string $token): Response
    {
        $r = $this->receipt($token);
        $store = Store::query()->find($r->store_id);

        return response()->view('pager.order', [
            'o' => $this->pager->orderPayload($r), 'token' => $token,
            'logo' => $store ? $this->pager->storeLogo($store) : null,
            'receiptUrl' => url('/r/'.$token),
            'tone' => $this->pager->tone($store),
            'gentle' => $store && ! CashierReviewService::partnerShop($store),
            'review' => app(CashierReviewService::class)->page($store, $token, (array) $r->items),
        ])->header('X-Robots-Tag', 'noindex');
    }

    /** Every pager ring with a play button: the owner listens before choosing (also inside the app). */
    public function tones(\Illuminate\Http\Request $request): Response
    {
        $tone = (string) $request->query('t', '');

        return response()->view('pager.tones', [
            'tones' => \App\Services\App\CashierPagerService::TONES,
            'selected' => array_key_exists($tone, \App\Services\App\CashierPagerService::TONES) ? $tone : null,
        ])->header('X-Robots-Tag', 'noindex')->header('X-Zad-Preview-Frame', '1');
    }

    public function orderStatus(string $token): JsonResponse
    {
        $r = $this->receipt($token);

        return response()->json(['data' => [
            'status' => $r->order_status, 'order_no' => $r->order_no, 'ready_at' => $r->order_ready_at ? \Illuminate\Support\Carbon::parse($r->order_ready_at)->toISOString() : null,
            'eta_at' => $r->order_status === 'preparing' ? $this->pager->orderPayload($r)['eta_at'] : null,
        ]])->header('Cache-Control', 'no-store');
    }

    /** The customer's stars for his order, and whether he opened Google. */
    public function review(Request $request, string $token): JsonResponse
    {
        $data = $request->validate(['stars' => ['required_without:google', 'integer', 'between:1,5'], 'google' => ['sometimes', 'accepted']]);
        app(CashierReviewService::class)->record($token, $data['stars'] ?? null, isset($data['google']));

        return response()->json(['message' => 'شكراً لك، وصل تقييمك.']);
    }

    public function card(string $token): Response
    {
        $c = $this->pager->card($token);

        return response()->view('pager.card', [
            'c' => $c,
            'qrSvg' => app(\App\Services\App\StoreTaxService::class)->qrSvg($c['url'], 190),
        ])->header('X-Robots-Tag', 'noindex');
    }

    private function joinStore(string $token): Store
    {
        $storeId = DB::table('cashier_loyalty_programs')->where('join_token', $token)->where('active', true)->value('store_id');
        abort_unless($storeId, 404);

        return Store::query()->findOrFail($storeId);
    }

    public function joinForm(string $token): Response
    {
        $store = $this->joinStore($token);

        return response()->view('pager.join', [
            'store' => $store, 'logo' => $this->pager->storeLogo($store), 'program' => $this->growth->program($store),
            'token' => $token, 'error' => null, 'exists' => false,
        ])->header('X-Robots-Tag', 'noindex');
    }

    /** A new customer joins by scanning the counter QR. An existing number does not reveal its card. */
    public function join(Request $request, string $token)
    {
        $store = $this->joinStore($token);
        $data = $request->validate(['phone' => ['required', 'string', 'max:20'], 'name' => ['nullable', 'string', 'max:60'],
            'consent' => ['accepted']], ['consent.accepted' => 'لازم توافق على حفظ رقمك عشان نسوي لك البطاقة.']);
        $phone = CashierGrowthService::normalizePhone($data['phone']);
        $view = fn (array $extra) => response()->view('pager.join', $extra + [
            'store' => $store, 'logo' => $this->pager->storeLogo($store), 'program' => $this->growth->program($store),
            'token' => $token, 'error' => null, 'exists' => false,
        ]);
        if ($phone === null) {
            return $view(['error' => 'اكتب رقم جوال سعودي صحيح، مثل 05XXXXXXXX.']);
        }
        $existing = DB::table('cashier_loyalty_members')->where('store_id', $store->id)->where('phone', $phone)->first();
        if ($existing) {
            return $view(['exists' => true]);
        }
        $id = DB::table('cashier_loyalty_members')->insertGetId([
            'store_id' => $store->id, 'phone' => $phone, 'name' => $data['name'] ?: null, 'created_at' => now(), 'updated_at' => now(),
        ] + (\Illuminate\Support\Facades\Schema::hasColumn('cashier_loyalty_members', 'phone_consent_at') ? ['phone_consent_at' => now()] : []));

        return redirect('/l/'.$this->pager->cardToken($id));
    }
}
