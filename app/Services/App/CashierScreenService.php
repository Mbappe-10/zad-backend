<?php

namespace App\Services\App;

use App\Models\CashierDevice;
use App\Models\Category;
use App\Models\Product;
use App\Models\SaleReceipt;
use App\Models\Store;
use App\Services\SaleReceiptService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Cashier Zad Pro screens: a TV or iPad shows the family's menu (designed by her),
 * pairs with a code like a streaming TV app, and shows the receipt QR right after
 * a customer pays. The "order from your phone" Zad Sync card is always on.
 */
class CashierScreenService
{
    public const KINDS = ['menu', 'customer'];

    public const THEMES = ['navy', 'white_orange', 'white_black', 'white_gold', 'night', 'white_navy', 'blue_orange', 'light', 'rose', 'forest'];

    public const LAYOUTS = ['grid', 'list', 'hero', 'compact', 'board', 'showcase',
        // Signature looks (Dec 2026), made for tall screens: «الملصق الحي», «كتاب المنيو», «الليل الفاخر».
        'sig_poster', 'sig_book', 'sig_night'];

    /** The pattern behind the signature looks (in the brand colour). */
    public const BACKDROPS = ['curtain', 'zinc', 'tiles', 'arches', 'plain'];

    /** Looks of the interactive showcase (one product at a time). */
    public const SHOWCASE_STYLES = ['bubbles', 'orbit', 'panel', 'spotlight', 'cards', 'polaroid',
        // 19 more (Dec 2026): cafés, restaurants, bakeries, fast food and juice bars.
        'kinetic', 'pour', 'editorial', 'sunlight', 'poster', 'minimal', 'weekly', 'collage', 'sizes', 'combo',
        'neon', 'origin', 'oven', 'carousel', 'pop', 'splash', 'layers', 'daypart', 'chef'];

    /** The shop's kind: picks the suggested marketing lines. */
    public const BUSINESS_TYPES = ['cafe', 'rest', 'bake', 'fast', 'juice'];

    public const QR_MODES = ['both', 'self', 'online', 'none'];

    private const PAIR_TTL = 600;

    private const RECEIPT_SECONDS = 60;

    public function __construct(
        private readonly CashierZadService $cashier,
        private readonly SaleReceiptService $receipts,
    ) {}

    public function enabled(Store $store): bool
    {
        return ! empty($this->cashier->entitlement($store->productiveFamily)['features']['menu_screens']);
    }

    // ------------------------------------------------------------ pairing

    /** A screen asks for a code to show; the owner claims it from her phone. */
    public function startPairing(): array
    {
        do {
            $code = (string) random_int(100000, 999999);
        } while (Cache::has('screen_pair_code:'.$code));
        $poll = Str::random(40);
        Cache::put('screen_pair_code:'.$code, $poll, self::PAIR_TTL);
        Cache::put('screen_pair_poll:'.$poll, ['code' => $code, 'token' => null], self::PAIR_TTL);

        return ['code' => $code, 'poll' => $poll, 'expires_in' => self::PAIR_TTL];
    }

    /**
     * A new menu/customer screen for the store, inside the screens limit.
     *
     * @return array{0: CashierDevice, 1: string}
     */
    public function createScreen(Store $store, string $kind, string $name, ?int $userId): array
    {
        return DB::transaction(function () use ($store, $kind, $name, $userId): array {
            Store::query()->whereKey($store->id)->lockForUpdate()->first();
            $limit = $this->cashier->settings()['screens_limit'];
            $count = CashierDevice::query()->where('store_id', $store->id)->whereIn('kind', self::KINDS)->whereNull('revoked_at')->count();
            abort_if($count >= $limit, 422, "وصلت للحد: {$limit} شاشات.");
            $token = Str::random(64);
            $device = CashierDevice::query()->create([
                'store_id' => $store->id,
                'kind' => $kind,
                'name' => $name,
                'token_hash' => hash('sha256', $token),
                'settings' => ['show_receipts' => true, 'receipt_devices' => []],
                'created_by_user_id' => $userId,
            ]);

            return [$device, $token];
        });
    }

    public function claim(Store $store, string $code, string $kind, string $name, ?int $userId): CashierDevice
    {
        $code = preg_replace('/\D/', '', $code);
        $poll = Cache::get('screen_pair_code:'.$code);
        abort_unless(is_string($poll), 422, 'الكود غير صحيح أو انتهى. حدّث الشاشة وجرّب مرة ثانية.');

        return DB::transaction(function () use ($store, $code, $poll, $kind, $name, $userId): CashierDevice {
            [$device, $token] = $this->createScreen($store, $kind, $name, $userId);
            Cache::put('screen_pair_poll:'.$poll, ['code' => $code, 'token' => $token], self::PAIR_TTL);
            Cache::forget('screen_pair_code:'.$code);

            return $device;
        });
    }

    /** The screen polls; it gets its token once, then the pairing is gone. */
    public function poll(string $poll): ?string
    {
        $row = Cache::get('screen_pair_poll:'.$poll);
        abort_unless(is_array($row), 410, 'انتهى الكود. حدّث الشاشة.');
        if (empty($row['token'])) {
            return null;
        }
        Cache::forget('screen_pair_poll:'.$poll);

        return $row['token'];
    }

    public function device(?string $token): CashierDevice
    {
        $device = $token ? CashierDevice::query()->where('token_hash', hash('sha256', $token))
            ->whereIn('kind', self::KINDS)->whereNull('revoked_at')->first() : null;
        abort_unless($device !== null, 401, 'هذه الشاشة غير مربوطة.');
        $device->forceFill(['last_seen_at' => now()])->saveQuietly();

        return $device;
    }

    // ------------------------------------------------------------ the menu design

    public function defaults(Store $store): array
    {
        return [
            'title' => (string) ($store->name_ar ?: 'المنيو'),
            'tagline' => '',
            'theme' => 'navy',
            'accent' => null,
            'layout' => 'grid',
            'font_scale' => 1.0,
            'rotate_seconds' => 12,
            'show_prices' => true,
            'show_sold_out' => true,
            'hide_sold_out' => false,
            'show_offer' => false,
            'offer_title' => 'عرض اليوم',
            'offer_text' => '',
            'offer_price' => '',
            'offer_product_id' => null,
            'hero_product_id' => null,
            'category_ids' => [],
            'hidden_product_ids' => [],
            'ticker' => '',
            // full = the whole product photo is shown; fill = the photo fills its frame (may crop).
            'image_fit' => 'full',
            'showcase_style' => 'bubbles',
            'showcase_seconds' => 5,
            // Ordered product ids for the showcase (empty = featured first, then all).
            'showcase_product_ids' => [],
            // Product id => short badge («جديدنا!», «الأكثر طلباً»...).
            'showcase_badges' => [],
            // [{name, from "HH:MM", to "HH:MM", offer_title, offer_text, offer_price, offer_product_id}]
            'dayparts' => [],
            // Mark today's best sellers on the menu.
            'show_hot' => true,
            // The shop's identity on every menu look, always in the look's reserved empty corner.
            'brand_show' => true,
            'brand_logo' => true,
            'brand_tagline' => true,
            'business_type' => 'cafe',
            // Signature looks: the brand's main colour (the accent is «accent») and the pattern behind.
            'brand_primary' => null,
            'backdrop' => 'curtain',
        ];
    }

    public function menu(Store $store): array
    {
        $row = Schema::hasTable('cashier_menus') ? DB::table('cashier_menus')->where('store_id', $store->id)->value('settings') : null;
        $saved = $row ? (array) json_decode((string) $row, true) : [];

        return array_replace($this->defaults($store), array_intersect_key($saved, $this->defaults($store)));
    }

    public function saveMenu(Store $store, array $data): array
    {
        $settings = array_replace($this->menu($store), array_intersect_key($data, $this->defaults($store)));
        DB::table('cashier_menus')->updateOrInsert(
            ['store_id' => $store->id],
            ['settings' => json_encode($settings, JSON_UNESCAPED_UNICODE), 'updated_at' => now(), 'created_at' => now()],
        );

        return $settings;
    }

    // ------------------------------------------------------------ what the screen shows

    public function feed(Store $store, ?CashierDevice $device = null): array
    {
        $menu = $this->menu($store);
        // A screen may have its own look (one on the showcase, another on the grid).
        foreach (['layout', 'showcase_style'] as $k) {
            $own = $device?->settings[$k] ?? null;
            if (is_string($own) && $own !== '') {
                $menu[$k] = $own;
            }
        }
        $hidden = array_map('intval', (array) $menu['hidden_product_ids']);
        $products = $this->shopProducts($store)->where('is_available', true)
            ->whereNotIn('id', $hidden ?: [0])->orderBy('id')->get();
        // A standalone cashier's clips play here and nowhere else.
        $clips = ProductVideoService::available() && CashierAccountService::isCashierOnly($store);
        $items = $products->map(fn (Product $p) => $this->productPayload($p) + [
            'video_url' => $clips && $p->video_published_at ? ProductVideoService::deliveryUrl($p->video_url) : null,
        ])->filter(
            fn ($p) => ! ($menu['hide_sold_out'] && $p['sold_out'])
        )->values();

        $categoryRows = Category::query()->whereIn('id', $products->pluck('category_id')->filter()->unique())->get(['id', 'name_ar', 'name_en'])->keyBy('id');
        $categoryNames = $categoryRows->map(fn ($c) => $c->name_ar);
        $order = array_map('intval', (array) $menu['category_ids']);
        $groups = $items->groupBy(fn ($p) => (int) ($p['category_id'] ?? 0));
        $keys = $groups->keys()->all();
        if ($order) {
            $keys = array_values(array_filter($order, fn ($id) => $groups->has($id)));
        }
        $categories = array_map(fn ($id) => [
            'id' => $id,
            'name' => $id ? ($categoryNames[$id] ?? 'منتجات') : 'منتجات',
            'name_en' => $id ? ($categoryRows[$id]->name_en ?? null) : null,
            'products' => $groups->get($id)->values(),
        ], $keys);

        $screen = $this->screenSettings($device);
        // Wall mode: this screen shows only its own categories, in the order the owner picked.
        if ($screen['category_ids'] !== []) {
            $byId = collect($categories)->keyBy('id');
            $categories = array_values(array_filter(array_map(fn ($id) => $byId->get($id), $screen['category_ids'])));
        }

        $daypart = $this->activeDaypart($menu);
        if ($daypart !== null) {
            $menu['show_offer'] = true;
            foreach (['offer_title', 'offer_text', 'offer_price', 'offer_product_id'] as $k) {
                if (($daypart[$k] ?? null) !== null && $daypart[$k] !== '') {
                    $menu[$k] = $daypart[$k];
                }
            }
        }

        $hot = ($menu['show_hot'] ?? true) ? $this->hotProductIds($store) : [];
        if ($hot !== []) {
            $mark = function (array $p) use ($hot): array {
                $p['is_hot'] = in_array((int) $p['id'], $hot, true);

                return $p;
            };
            $categories = array_map(fn (array $c) => ['products' => collect($c['products'])->map($mark)->values()] + $c, $categories);
            $items = $items->map($mark);
        }

        $publicWeb = rtrim((string) config('zad_runtime.public_web_url', 'https://zad-sync-sa.onrender.com'), '/');
        // A standalone cashier has no store in the Zad Sync market: no «اطلب من جوالك» delivery QR, only self-order.
        $marketStore = ! CashierAccountService::isCashierOnly($store);

        return [
            'store' => [
                'id' => $store->id,
                'name' => $store->name_ar,
                // The brand in English (e.g. JOINT), written large on the signature looks.
                'name_en' => $store->name_en,
                'logo_url' => $this->url($store->logo_path),
            ],
            'menu' => $menu,
            'categories' => $categories,
            'showcase' => $this->showcase($menu, $items),
            'offer_product' => $menu['offer_product_id'] ? $items->firstWhere('id', (int) $menu['offer_product_id']) : null,
            'hero_product' => $menu['hero_product_id'] ? $items->firstWhere('id', (int) $menu['hero_product_id']) : ($items->first() ?: null),
            // Always shown: customers can order online later and Zad Sync delivers to their door.
            'zad' => $marketStore ? [
                'store_url' => $publicWeb.'/stores/'.$store->id,
                'title' => 'اطلب من جوالك',
                'text' => 'امسح وافتح المتجر في زاد سينك — نوصّلك لين باب بيتك',
            ] : null,
            // Self-service at the counter: scan, order, pay at the cashier (Cashier Zad Pro).
            'self_order' => in_array($screen['qr'], ['both', 'self'], true) ? $this->selfOrder($store) : null,
            'show_online_qr' => $marketStore && in_array($screen['qr'], ['both', 'online'], true),
            // Per-screen behaviour; times are synced to the server clock so a wall of screens moves together.
            'screen' => $screen,
            'daypart' => $daypart['name'] ?? null,
            'hot_product_ids' => $hot,
            'server_time_ms' => (int) floor(microtime(true) * 1000),
            'device' => $device ? ['id' => $device->id, 'name' => $device->name, 'kind' => $device->kind] : null,
            'enabled' => $this->enabled($store),
            'refreshed_at' => now()->toISOString(),
        ];
    }

    /** Per-screen settings with their defaults. */
    public function screenSettings(?CashierDevice $device): array
    {
        $s = (array) ($device?->settings ?? []);
        $playlist = array_values(array_filter((array) ($s['playlist'] ?? []), fn ($l) => in_array($l, self::LAYOUTS, true)));

        return [
            'playlist' => $playlist,
            'playlist_seconds' => max(8, min(600, (int) ($s['playlist_seconds'] ?? 30))),
            'qr' => in_array($s['qr'] ?? null, self::QR_MODES, true) ? $s['qr'] : 'both',
            'category_ids' => array_values(array_map('intval', (array) ($s['category_ids'] ?? []))),
            'show_ready' => ($s['show_ready'] ?? true) !== false,
        ];
    }

    /** Categories that have active products, for picking a screen's share of the wall. */
    public function storeCategories(Store $store): array
    {
        $ids = $this->shopProducts($store)
            ->whereNotNull('category_id')->distinct()->pluck('category_id');
        $rows = Category::query()->whereIn('id', $ids)->get(['id', 'name_ar'])
            ->map(fn ($c) => ['id' => (int) $c->id, 'name' => (string) $c->name_ar])->values()->all();
        if ($this->shopProducts($store)->whereNull('category_id')->exists()) {
            $rows[] = ['id' => 0, 'name' => 'منتجات'];
        }

        return $rows;
    }

    /** The time-of-day offer running now (Riyadh time), if any. Handles windows past midnight. */
    public function activeDaypart(array $menu, ?\Carbon\CarbonInterface $at = null): ?array
    {
        $now = ($at ?? now())->copy()->setTimezone('Asia/Riyadh')->format('H:i');
        foreach ((array) ($menu['dayparts'] ?? []) as $part) {
            $from = (string) ($part['from'] ?? '');
            $to = (string) ($part['to'] ?? '');
            if ($from === '' || $to === '' || $from === $to) {
                continue;
            }
            $inside = $from < $to ? ($now >= $from && $now < $to) : ($now >= $from || $now < $to);
            if ($inside) {
                return (array) $part;
            }
        }

        return null;
    }

    /** Today's three best sellers at the counter (at least 2 sold), refreshed every 5 minutes. */
    public function hotProductIds(Store $store): array
    {
        return \Illuminate\Support\Facades\Cache::remember('menu-hot:'.$store->id, 300, function () use ($store): array {
            $since = now('Asia/Riyadh')->startOfDay()->utc();
            $counts = [];
            SaleReceipt::query()->where('store_id', $store->id)->where('status', 'paid')
                ->where('issued_at', '>=', $since)->latest('id')->limit(800)->get(['items'])
                ->each(function (SaleReceipt $r) use (&$counts): void {
                    foreach ((array) $r->items as $item) {
                        $id = (int) ($item['product_id'] ?? 0);
                        if ($id > 0) {
                            $counts[$id] = ($counts[$id] ?? 0) + (int) ($item['quantity'] ?? 1);
                        }
                    }
                });
            arsort($counts);
            $top = array_filter($counts, fn ($n) => $n >= 2);

            return array_map('intval', array_slice(array_keys($top), 0, 3));
        });
    }

    /** Order numbers called «ready» in the last 10 minutes, for the big «جاهز» banner. */
    public function readyOrders(CashierDevice $device): array
    {
        if (! $this->screenSettings($device)['show_ready'] || ! Schema::hasColumn('sale_receipts', 'order_ready_at')) {
            return [];
        }

        return SaleReceipt::query()->where('store_id', $device->store_id)->where('order_status', 'ready')
            ->where('order_ready_at', '>=', now()->subMinutes(10))->orderByDesc('order_ready_at')->limit(8)
            ->pluck('order_no')->map(fn ($n) => (int) $n)->values()->all();
    }

    private function selfOrder(Store $store): ?array
    {
        $orders = app(CashierSelfOrderService::class);
        if (! $orders->available($store)) {
            return null;
        }

        return [
            'url' => $orders->url($store),
            'title' => 'اطلب الحين وادفع عند الكاشير',
            'text' => 'امسح، اختر طلبك من جوالك، وادفع عند الكاشير برقم طلبك',
        ];
    }

    /** The receipt QR the menu screen shows for a minute after a customer pays. */
    public function receipt(CashierDevice $device): ?array
    {
        $settings = (array) ($device->settings ?? []);
        if (($settings['show_receipts'] ?? true) === false) {
            return null;
        }
        $from = array_map('intval', (array) ($settings['receipt_devices'] ?? []));
        $receipt = SaleReceipt::query()->where('store_id', $device->store_id)->where('status', 'paid')
            ->where('sale_type', '!=', SaleReceipt::TYPE_PLATFORM)
            ->where('issued_at', '>=', now()->subSeconds(self::RECEIPT_SECONDS))
            ->when($from && Schema::hasColumn('sale_receipts', 'cashier_device_id'), fn ($q) => $q->whereIn('cashier_device_id', $from))
            ->latest('id')->first();
        // A partner's family-goods sale (agency invoice) at this store's cashier shows its QR the same way.
        $agency = $this->latestAgencyInvoice($device);
        if ($agency !== null && ($receipt === null || $agency['issued_at'] > $receipt->issued_at)) {
            return $agency['payload'];
        }
        if ($receipt === null) {
            return null;
        }

        return [
            'id' => $receipt->id,
            'number' => $receipt->number,
            'total' => (float) $receipt->total,
            'method_label' => SaleReceiptService::METHOD_LABELS[$receipt->payment_method] ?? $receipt->payment_method,
            'url' => $this->receipts->publicUrl($receipt),
            'store_name' => $receipt->store_name,
            'seconds_left' => max(0, self::RECEIPT_SECONDS - (int) $receipt->issued_at->diffInSeconds(now())),
        ];
    }

    /** @return array{issued_at: \Illuminate\Support\Carbon, payload: array}|null */
    private function latestAgencyInvoice(CashierDevice $device): ?array
    {
        if (! Schema::hasTable('partner_sales') || ! Schema::hasColumn('partner_sales', 'public_token')) {
            return null;
        }
        $store = \App\Models\Store::query()->find($device->store_id);
        $partnerId = $store ? \App\Models\PartnerAccount::query()->where('productive_family_id', $store->productive_family_id)->value('id') : null;
        if (! $partnerId) {
            return null;
        }
        $sale = \App\Models\PartnerSale::query()->where('partner_account_id', $partnerId)->where(fn ($q) => $q->whereNull('channel')->orWhere('channel', 'pos'))
            ->where('created_at', '>=', now()->subSeconds(self::RECEIPT_SECONDS))->whereNotNull('public_token')->latest('id')->first();
        if ($sale === null) {
            return null;
        }
        $agent = (array) $sale->agent;

        return ['issued_at' => $sale->created_at, 'payload' => [
            'id' => 'a'.$sale->id,
            'number' => $sale->invoice_number,
            'total' => (float) $sale->total,
            'method_label' => \App\Services\Partners\PartnerAgencyInvoiceService::METHODS[$sale->payment_method] ?? $sale->payment_method,
            'url' => app(\App\Services\Partners\PartnerAgencyInvoiceService::class)->publicUrl($sale),
            'store_name' => $agent['name'] ?? null,
            'seconds_left' => max(0, self::RECEIPT_SECONDS - (int) $sale->created_at->diffInSeconds(now())),
        ]];
    }

    /** @param \Illuminate\Support\Collection<int, array> $items */
    private function showcase(array $menu, $items): array
    {
        $ids = array_map('intval', (array) $menu['showcase_product_ids']);
        $badges = (array) $menu['showcase_badges'];
        $auto = fn () => $items->reject(fn ($p) => $p['sold_out'])->sortByDesc(fn ($p) => $p['is_featured'] ? 1 : 0)->take(8);
        $chosen = $ids
            ? collect($ids)->map(fn ($id) => $items->firstWhere('id', $id))->filter()->reject(fn ($p) => $p['sold_out'])
            : $auto();
        // Picked products that are all gone, hidden or sold out must not leave the screen empty.
        if ($chosen->isEmpty()) {
            $chosen = $auto();
        }

        return $chosen->map(fn ($p) => $p + [
            'badge' => (string) ($badges[(string) $p['id']] ?? $badges[$p['id']] ?? ''),
        ])->values()->all();
    }

    /**
     * Products the shop sells in store: the same list the cashier shows. Market approval («pending») is about the
     * online market only, so it must not hide a product from the shop's own menu screens. Archived, deleted and
     * partner families' products (sold through «منتجات الأسر») stay out.
     */
    public function shopProducts(Store $store): \Illuminate\Database\Eloquent\Builder
    {
        return Product::query()->where('store_id', $store->id)->whereNull('deleted_at')
            ->whereNotIn('status', ['archived', 'rejected'])
            ->when(\Illuminate\Support\Facades\Schema::hasColumn('products', 'partner_family_product_id'), fn ($q) => $q->whereNull('partner_family_product_id'));
    }

    /** @var array<int, \Illuminate\Support\Collection> counter prices per store, read once */
    private array $pricing = [];

    public function productPayload(Product $p): array
    {
        $first = is_array($p->images) ? ($p->images[0] ?? null) : null;
        $this->pricing[$p->store_id] ??= app(CashierPricingService::class)->settings((int) $p->store_id);
        $row = $this->pricing[$p->store_id]->get($p->id);
        $soldOut = (bool) ($p->track_stock ?? false) && (int) $p->stock_quantity <= 0;

        return [
            'id' => $p->id,
            'category_id' => $p->category_id,
            'name' => $p->name_ar,
            'name_en' => $p->name_en,
            'description' => $p->description_ar,
            // Screens and self-order are the shop's own: they show the counter price.
            'price' => CashierPricingService::shopPrice($p, $row),
            // Per serving, shown next to the price on every menu look (Saudi FDA).
            'calories' => $p->calories === null ? null : (int) $p->calories,
            'compare_at_price' => CashierPricingService::basePrice($p, $row),
            'image_url' => is_string($first) ? $this->url($first) : null,
            'sold_out' => $soldOut,
            'stock_left' => ($p->track_stock ?? false) ? max(0, (int) $p->stock_quantity) : null,
            'is_featured' => (bool) ($p->is_featured ?? false),
        ];
    }

    private function url(?string $path): ?string
    {
        if ($path === null || trim($path) === '') {
            return null;
        }

        return str_starts_with($path, 'http://') || str_starts_with($path, 'https://')
            ? $path : Storage::disk('public')->url(ltrim($path, '/'));
    }

    public function devicePayload(CashierDevice $d): array
    {
        return [
            'id' => $d->id,
            'kind' => $d->kind,
            'name' => $d->name,
            'settings' => array_replace(['show_receipts' => true, 'receipt_devices' => [], 'layout' => null, 'showcase_style' => null],
                (array) ($d->settings ?? []), $this->screenSettings($d)),
            'online' => $d->last_seen_at !== null && $d->last_seen_at->gt(now()->subMinutes(2)),
            'last_seen_at' => $d->last_seen_at?->toISOString(),
        ];
    }
}
