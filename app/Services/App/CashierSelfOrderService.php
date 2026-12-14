<?php

namespace App\Services\App;

use App\Models\CashierSelfOrder;
use App\Models\Product;
use App\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Self-service ordering at the counter (Cashier Zad Pro).
 *
 * The customer scans the store's QR, picks from the same menu the screens show and
 * sends the order. Prices come from the products, never from the phone. The order
 * waits at the cashier, who loads it into a sale and takes payment there.
 */
class CashierSelfOrderService
{
    /** Open orders per store at once, so a prank can't flood the counter. */
    public const MAX_OPEN = 40;

    /** Open orders one phone/IP may hold at once. */
    public const MAX_OPEN_PER_CLIENT = 3;

    /** Waiting orders older than this drop off the cashier's list. */
    public const EXPIRE_MINUTES = 90;

    /** Colours the owner can pick for the self-order menu (key => [background, ink, muted, accent, accent 2, text on accent, line]). */
    public const THEMES = [
        'gold' => ['#FFFDF8', '#1B1712', '#8A8170', '#C49A3C', '#E9C977', '#1B1712', '#F0E9DA'],
        'orange' => ['#FFF8F1', '#2A160B', '#8B6E5A', '#F47B20', '#FFB15E', '#FFFFFF', '#F6E3D1'],
        'navy' => ['#F7F8FC', '#101629', '#6B7385', '#B8923A', '#E2C26F', '#101629', '#E6E9F2'],
        'olive' => ['#F6F8F3', '#1D2A1F', '#6F7D6C', '#5F8A4E', '#C9B26B', '#FFFFFF', '#E3EADC'],
        'rose' => ['#FFF7F6', '#2B1518', '#8F6F72', '#C0717A', '#E7B6A0', '#FFFFFF', '#F5E2E0'],
        'teal' => ['#F3FBFA', '#0C2A2A', '#5F7C7B', '#0FA3A3', '#6FE0C8', '#06302F', '#DCEFED'],
    ];

    public function theme(Store $store): string
    {
        $key = (string) ($store->self_order_theme ?? '');

        return array_key_exists($key, self::THEMES) ? $key : 'gold';
    }

    /** @return array<string, string> */
    public function palette(Store $store): array
    {
        [$bg, $ink, $mute, $acc, $acc2, $onAcc, $line] = self::THEMES[$this->theme($store)];

        return compact('bg', 'ink', 'mute', 'acc', 'acc2', 'onAcc', 'line');
    }

    public function __construct(
        private readonly CashierZadService $cashier,
        private readonly CashierScreenService $screens,
    ) {}

    public function ready(): bool
    {
        return Schema::hasTable('cashier_self_orders') && Schema::hasColumn('stores', 'self_order_token');
    }

    public function available(Store $store): bool
    {
        // A standalone cashier («كاشير مستقل») has no market store (status cashier_only) but sells at its counter,
        // so self-order works for it too.
        $open = in_array($store->status, ['active', CashierAccountService::STORE_STATUS], true);
        if (! $this->ready() || ! ($store->self_order_enabled ?? true) || ! $open) {
            return false;
        }

        return ($this->cashier->entitlement($store->productiveFamily)['tier'] ?? null) === 'pro';
    }

    public function token(Store $store): string
    {
        if (! $store->self_order_token) {
            $store->forceFill(['self_order_token' => Str::random(24)])->save();
        }

        return (string) $store->self_order_token;
    }

    public function url(Store $store): string
    {
        return rtrim((string) config('app.url'), '/').'/s/'.$this->token($store);
    }

    public function storeByToken(string $token): Store
    {
        abort_unless($this->ready() && preg_match('/^[A-Za-z0-9]{16,40}$/', $token) === 1, 404);
        $store = Store::query()->where('self_order_token', $token)->firstOrFail();
        abort_unless($this->available($store), 404);

        return $store;
    }

    /** The same products and categories the menu screens show. */
    public function menu(Store $store): array
    {
        $feed = $this->screens->feed($store);

        return [
            'store' => $feed['store'],
            'categories' => collect($feed['categories'])->map(fn (array $c) => [
                'name' => $c['name'],
                'products' => collect($c['products'])->filter(fn ($p) => ! $p['sold_out'])->values()->all(),
            ])->filter(fn (array $c) => $c['products'] !== [])->values()->all(),
        ];
    }

    /**
     * @param  array<int, array{product_id:int, quantity:int}>  $lines
     */
    public function place(Store $store, array $lines, ?string $name, ?string $phone, ?string $note, ?string $clientIp): CashierSelfOrder
    {
        $quantities = [];
        foreach ($lines as $line) {
            $id = (int) ($line['product_id'] ?? 0);
            $qty = (int) ($line['quantity'] ?? 0);
            if ($id > 0 && $qty > 0) {
                $quantities[$id] = min(20, ($quantities[$id] ?? 0) + $qty);
            }
        }
        if ($quantities === []) {
            throw ValidationException::withMessages(['items' => 'اختر صنف واحد على الأقل.']);
        }

        $allowed = collect($this->menu($store)['categories'])->flatMap(fn ($c) => $c['products'])->keyBy('id');
        $products = Product::query()->where('store_id', $store->id)->whereIn('id', array_keys($quantities))->get()->keyBy('id');
        $items = [];
        $total = 0.0;
        foreach ($quantities as $id => $qty) {
            $product = $products->get($id);
            if (! $product || ! $allowed->has($id)) {
                throw ValidationException::withMessages(['items' => 'أحد الأصناف ما عاد متوفر، حدّث الصفحة.']);
            }
            $price = round((float) $product->price, 2);
            $items[] = ['product_id' => $id, 'name' => (string) $product->name_ar, 'unit_price' => $price, 'quantity' => $qty];
            $total += $price * $qty;
        }

        $since = now()->subMinutes(self::EXPIRE_MINUTES);
        $open = CashierSelfOrder::query()->where('store_id', $store->id)
            ->whereIn('status', [CashierSelfOrder::WAITING, CashierSelfOrder::TAKEN])->where('created_at', '>=', $since);
        if ((clone $open)->count() >= self::MAX_OPEN) {
            throw ValidationException::withMessages(['items' => 'الكاشير عليه ضغط الحين، اطلب منه مباشرة.']);
        }
        if ($clientIp && (clone $open)->where('client_ip', $clientIp)->count() >= self::MAX_OPEN_PER_CLIENT) {
            throw ValidationException::withMessages(['items' => 'عندك طلبات مفتوحة، ادفعها عند الكاشير أول.']);
        }

        return DB::transaction(function () use ($store, $items, $total, $name, $phone, $note, $clientIp): CashierSelfOrder {
            Store::query()->whereKey($store->id)->lockForUpdate()->first();
            $dayStart = now('Asia/Riyadh')->startOfDay()->utc();
            $last = (int) CashierSelfOrder::query()->where('store_id', $store->id)->where('created_at', '>=', $dayStart)->max('number');

            return CashierSelfOrder::query()->create([
                'store_id' => $store->id,
                'number' => $last + 1,
                'public_token' => Str::random(40),
                'items' => $items,
                'total' => round($total, 2),
                'customer_name' => $name ? Str::limit(strip_tags(trim($name)), 60, '') : null,
                'customer_phone' => $phone ? preg_replace('/[^0-9+]/', '', $phone) : null,
                'note' => $note ? Str::limit(strip_tags(trim($note)), 200, '') : null,
                'status' => CashierSelfOrder::WAITING,
                'client_ip' => $clientIp,
            ]);
        });
    }

    /** What the cashier sees: orders waiting or being rung up in the last 90 minutes. */
    public function live(Store $store): array
    {
        if (! $this->ready()) {
            return ['orders' => [], 'url' => null, 'enabled' => false, 'theme' => 'gold', 'themes' => array_keys(self::THEMES)];
        }
        // Open orders: not paid yet, or paid but not handed over. A paid order stays
        // so the counter can still set its time and press "ready".
        $orders = CashierSelfOrder::query()->where('store_id', $store->id)
            ->where('created_at', '>=', now()->subMinutes(self::EXPIRE_MINUTES))
            ->where(function ($q): void {
                $q->whereIn('status', [CashierSelfOrder::WAITING, CashierSelfOrder::TAKEN])
                    ->orWhere(fn ($p) => $p->where('status', CashierSelfOrder::PAID)->whereNull('collected_at'));
            })
            ->orderBy('created_at')->get();

        return [
            'orders' => $orders->map(fn (CashierSelfOrder $o) => $this->payload($o) + ['store_name' => $store->name_ar])->values()->all(),
            'url' => $this->available($store) ? $this->url($store) : null,
            'enabled' => $this->available($store),
            'theme' => $this->theme($store),
            'themes' => array_keys(self::THEMES),
        ];
    }

    public function find(Store $store, int $id): CashierSelfOrder
    {
        return CashierSelfOrder::query()->where('store_id', $store->id)->findOrFail($id);
    }

    public function setStatus(CashierSelfOrder $order, string $status, ?int $receiptId = null): CashierSelfOrder
    {
        abort_if(in_array($order->status, [CashierSelfOrder::PAID, CashierSelfOrder::CANCELLED], true), 422, 'هذا الطلب مقفل.');
        $fill = ['status' => $status];
        if ($status === CashierSelfOrder::TAKEN) {
            $fill['taken_at'] = now();
        }
        if ($status === CashierSelfOrder::PAID) {
            $fill['paid_at'] = now();
            if ($receiptId) {
                $belongs = DB::table('sale_receipts')->where('id', $receiptId)->where('store_id', $order->store_id)->exists();
                abort_unless($belongs, 422, 'الفاتورة مو لهذا المتجر.');
                $fill['sale_receipt_id'] = $receiptId;
            }
        }
        $order->forceFill($fill)->save();

        return $order;
    }

    /** The counter gives the order a preparation time (1–180 minutes). */
    public function setEta(CashierSelfOrder $order, int $minutes): CashierSelfOrder
    {
        abort_if($order->status === CashierSelfOrder::CANCELLED, 422, 'هذا الطلب ملغي.');
        $order->forceFill(['eta_minutes' => max(1, min(180, $minutes)), 'eta_set_at' => now(), 'ready_at' => null])->save();

        return $order;
    }

    /** "Ready": the customer's order page rings. "Collected" closes it. */
    public function markReady(CashierSelfOrder $order): CashierSelfOrder
    {
        abort_if($order->status === CashierSelfOrder::CANCELLED, 422, 'هذا الطلب ملغي.');
        $order->forceFill(['ready_at' => now()])->save();

        return $order;
    }

    public function markCollected(CashierSelfOrder $order): CashierSelfOrder
    {
        $order->forceFill(['collected_at' => now()])->save();

        return $order;
    }

    private function etaAt(CashierSelfOrder $o): ?string
    {
        return $o->eta_minutes && $o->eta_set_at ? $o->eta_set_at->copy()->addMinutes((int) $o->eta_minutes)->toISOString() : null;
    }

    public function payload(CashierSelfOrder $o): array
    {
        return [
            'id' => $o->id,
            'number' => (int) $o->number,
            'status' => $o->status,
            'items' => $o->items,
            'total' => (float) $o->total,
            'customer_name' => $o->customer_name,
            'customer_phone' => $o->customer_phone,
            'note' => $o->note,
            'created_at' => $o->created_at?->toISOString(),
            'minutes_ago' => (int) $o->created_at?->diffInMinutes(now()),
            'eta_minutes' => $o->eta_minutes,
            'eta_at' => $this->etaAt($o),
            'ready' => $o->ready_at !== null,
            'paid' => $o->status === CashierSelfOrder::PAID,
        ];
    }

    /** What the customer's phone shows after sending. */
    public function publicPayload(CashierSelfOrder $o): array
    {
        $expired = $o->status === CashierSelfOrder::WAITING && $o->created_at?->lt(now()->subMinutes(self::EXPIRE_MINUTES));

        return [
            'number' => (int) $o->number,
            'status' => $expired ? 'expired' : $o->status,
            'items' => collect($o->items)->map(fn ($i) => ['name' => $i['name'], 'quantity' => $i['quantity'], 'unit_price' => $i['unit_price']])->all(),
            'total' => (float) $o->total,
            'eta_at' => $this->etaAt($o),
            'ready' => $o->ready_at !== null && $o->collected_at === null,
            'collected' => $o->collected_at !== null,
        ];
    }
}
