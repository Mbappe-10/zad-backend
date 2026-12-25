<?php

namespace App\Http\Controllers\Api\Receipts;

use App\Http\Controllers\Controller;
use App\Models\CashierSelfOrder;
use App\Services\App\CashierPagerService;
use App\Services\App\CashierSelfOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The page a customer opens by scanning the self-order QR at the counter. */
class PublicSelfOrderController extends Controller
{
    public function __construct(
        private readonly CashierSelfOrderService $orders,
        private readonly CashierPagerService $pager,
    ) {}

    public function menu(Request $request, string $token): Response
    {
        // ?pv=<signature> is the owner's preview from the cashier: any look and colour, works while self-order
        // is off, and the order button does not send.
        $preview = is_string($request->query('pv')) ? $this->orders->storeForPreview($token, (string) $request->query('pv')) : null;
        $store = $preview ?? $this->orders->storeByToken($token);
        $look = $this->orders->look($store);
        $theme = null;
        if ($preview) {
            $askLook = (string) $request->query('look', '');
            $look = in_array($askLook, CashierSelfOrderService::LOOKS, true) ? $askLook : $look;
            $theme = (string) $request->query('theme', '');
        }

        $menu = $this->orders->menu($store);
        // Visitors' languages (Hajj / Umrah): names in English when the owner set one.
        $lang = \App\Support\SelfOrderI18n::lang((string) $request->query('lang', ''));
        if ($lang !== 'ar') {
            $menu['store']['name'] = ($menu['store']['name_en'] ?? null) ?: $menu['store']['name'];
            $menu['categories'] = collect($menu['categories'])->map(fn (array $c) => ['name' => ($c['name_en'] ?? null) ?: $c['name'],
                'products' => collect($c['products'])->map(fn (array $p) => ['name' => ($p['name_en'] ?? null) ?: $p['name']] + $p)->all()] + $c)->all();
        }
        // The looks draw the menu in the browser from this list.
        $cats = collect($menu['categories'])->map(fn (array $c) => [
            'name' => $c['name'],
            'products' => collect($c['products'])->map(fn (array $p) => [
                'id' => (string) $p['id'],
                'name' => $p['name'],
                'price' => (float) $p['price'],
                'img' => $p['image_url'] ?? null,
                'desc' => (string) ($p['description'] ?? ''),
                'kcal' => isset($p['calories']) ? (int) $p['calories'] : null,
            ])->values()->all(),
        ])->values()->all();

        $response = response()->view('self-order.menu', [
            'menu' => $menu,
            'cats' => $cats,
            'logo' => $this->pager->storeLogo($store),
            'token' => $token,
            'c' => $this->orders->palette($store, $theme),
            'look' => $look,
            'preview' => $preview !== null,
            'lang' => $lang,
            'langs' => \App\Support\SelfOrderI18n::LANGS,
            't' => \App\Support\SelfOrderI18n::strings($lang),
        ])->header('X-Robots-Tag', 'noindex')->header('Cache-Control', 'no-store');
        if ($preview) {
            // Shown inside the owner's cashier (another origin) as a phone preview.
            $response->header('X-Zad-Preview-Frame', '1');
        }

        return $response;
    }

    public function place(Request $request, string $token): JsonResponse
    {
        $store = $this->orders->storeByToken($token);
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:30'],
            'items.*.product_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:20'],
            'customer_name' => ['nullable', 'string', 'max:60'],
            'customer_phone' => ['nullable', 'string', 'regex:/^\+?[0-9\s-]{9,15}$/'],
            'note' => ['nullable', 'string', 'max:200'],
            'phone_consent' => ['nullable', 'boolean'],
        ], ['customer_phone.regex' => 'رقم الجوال غير صحيح.']);
        // A phone is kept only with the customer's consent (PDPL); without it the order goes, without the phone.
        $phone = ! empty($data['customer_phone']) && ($data['phone_consent'] ?? false) ? $data['customer_phone'] : null;

        $order = $this->orders->place($store, $data['items'], $data['customer_name'] ?? null,
            $phone, $data['note'] ?? null, $request->ip());
        if ($phone !== null && \Illuminate\Support\Facades\Schema::hasColumn('cashier_self_orders', 'phone_consent_at')) {
            $order->forceFill(['phone_consent_at' => now()])->save();
        }

        return response()->json([
            'message' => 'وصل طلبك للكاشير.',
            'data' => $this->orders->publicPayload($order) + ['url' => url('/s/'.$token.'/o/'.$order->public_token)],
        ], 201);
    }

    public function show(string $token, string $order): Response
    {
        $store = $this->orders->storeByToken($token);
        $row = $this->order($store->id, $order);

        return response()->view('self-order.status', [
            'o' => $this->orders->publicPayload($row),
            'store' => $store,
            'logo' => $this->pager->storeLogo($store),
            'statusUrl' => url('/api/v1/self-order/'.$token.'/orders/'.$order.'/status'),
            'menuUrl' => url('/s/'.$token),
            'c' => $this->orders->palette($store),
            'tone' => $this->pager->tone($store),
            'gentle' => ! \App\Services\App\CashierReviewService::partnerShop($store),
            'review' => app(\App\Services\App\CashierReviewService::class)->page($store, $order, (array) $row->items),
        ])->header('X-Robots-Tag', 'noindex')->header('Cache-Control', 'no-store');
    }

    public function status(string $token, string $order): JsonResponse
    {
        $store = $this->orders->storeByToken($token);

        return response()->json(['data' => $this->orders->publicPayload($this->order($store->id, $order))]);
    }

    private function order(int $storeId, string $token): CashierSelfOrder
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{40}$/', $token) === 1, 404);

        return CashierSelfOrder::query()->where('store_id', $storeId)->where('public_token', $token)->firstOrFail();
    }
}
