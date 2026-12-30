<?php

namespace App\Services\App;

use App\Models\SaleReceipt;
use App\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * «شاشتك في جوالك» — the customer's own phone as the customer display.
 *
 * Each counter has a fixed QR sticker (a station). The customer scans it and taps «اعرض طلبي»;
 * from then on the cashier's cart shows on his phone as it is rung up. When the sale is saved
 * with that station, his session turns into the receipt, the pager and the loyalty card, and
 * the sticker is free for the next customer. A phone sees only the session bound to its own
 * random key; a scan at a counter that is serving someone waits for its turn.
 */
class CashierMirrorService
{
    public const MAX_STATIONS = 20;

    /** A phone counts as connected while it asked within this many seconds. */
    public const LIVE_SECONDS = 20;

    /** How long a paid session stays readable on the customer's phone. */
    public const PAID_MINUTES = 120;

    /** A phone that joined and went silent this long does not get the next customer's order. */
    public const GONE_SECONDS = 120;

    /** An order rung up within this time still belongs to its customer, even if his phone is locked. */
    public const ORDER_SECONDS = 600;

    private static ?bool $ready = null;

    public function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('cashier_mirror_sessions');
    }

    /** The store's counters (a first «كاشير ١» is made on first use). */
    public function stations(Store $store): array
    {
        if (! DB::table('cashier_mirror_stations')->where('store_id', $store->id)->exists()) {
            $this->create($store, 'كاشير ١');
        }

        return DB::table('cashier_mirror_stations')->where('store_id', $store->id)->where('is_active', true)
            ->orderBy('id')->get()->map(fn ($s) => $this->stationPayload($s))->all();
    }

    public function create(Store $store, string $name): array
    {
        abort_if(DB::table('cashier_mirror_stations')->where('store_id', $store->id)->where('is_active', true)->count() >= self::MAX_STATIONS,
            422, 'وصلت الحد ('.self::MAX_STATIONS.' ملصق).');
        $id = DB::table('cashier_mirror_stations')->insertGetId([
            'store_id' => $store->id, 'name' => mb_substr(trim($name), 0, 40), 'token' => Str::random(40),
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $this->stationPayload(DB::table('cashier_mirror_stations')->find($id));
    }

    public function rename(Store $store, int $id, string $name): array
    {
        $s = $this->station($store, $id);
        DB::table('cashier_mirror_stations')->where('id', $s->id)->update(['name' => mb_substr(trim($name), 0, 40), 'updated_at' => now()]);

        return $this->stationPayload(DB::table('cashier_mirror_stations')->find($s->id));
    }

    /** Takes a sticker out of use (a lost or torn one); its QR stops working. */
    public function retire(Store $store, int $id): void
    {
        $s = $this->station($store, $id);
        DB::table('cashier_mirror_stations')->where('id', $s->id)->update(['is_active' => false, 'updated_at' => now()]);
    }

    public function station(Store $store, int $id): object
    {
        $s = DB::table('cashier_mirror_stations')->where('store_id', $store->id)->where('id', $id)->where('is_active', true)->first();
        abort_unless($s, 404, 'الملصق غير موجود.');

        return $s;
    }

    public function stationByToken(string $token): ?object
    {
        return DB::table('cashier_mirror_stations')->where('token', $token)->where('is_active', true)->first();
    }

    public function url(object $station): string
    {
        return rtrim((string) config('app.url'), '/').'/k/'.$station->token;
    }

    private function stationPayload(object $s): array
    {
        return ['id' => (int) $s->id, 'name' => $s->name, 'url' => $this->url($s), 'linked' => $this->linked((int) $s->id)];
    }

    private function open(int $stationId): ?object
    {
        return DB::table('cashier_mirror_sessions')->where('station_id', $stationId)->where('status', 'open')->orderByDesc('id')->first();
    }

    /** A customer's phone is looking at this counter right now. */
    public function linked(int $stationId): bool
    {
        $s = $this->open($stationId);

        return $s && $s->client_hash && $s->last_seen_at && now()->diffInSeconds($s->last_seen_at, true) <= self::LIVE_SECONDS;
    }

    // ---------------- the cashier ----------------

    /**
     * The cart as the cashier sees it now: the open session shows it at once.
     *
     * @param  array<int, array{name: string, quantity: int, unit_price: float}>  $items
     */
    public function pushCart(Store $store, int $stationId, array $items, float $discount = 0, bool $vatIncluded = true): array
    {
        $station = $this->station($store, $stationId);
        $lines = [];
        foreach (array_slice($items, 0, 80) as $i) {
            $qty = max(1, min(999, (int) ($i['quantity'] ?? 1)));
            $price = round(max(0, (float) ($i['unit_price'] ?? 0)), 2);
            $lines[] = [
                'name' => mb_substr(trim((string) ($i['name'] ?? '')), 0, 80),
                'quantity' => $qty, 'unit_price' => $price, 'line_total' => round($qty * $price, 2),
                'base_price' => (float) ($i['base_price'] ?? 0) > $price ? round((float) $i['base_price'], 2) : null,
                'image_url' => isset($i['image_url']) && str_starts_with((string) $i['image_url'], 'https://') ? (string) $i['image_url'] : null,
            ];
        }
        $gross = round(array_sum(array_column($lines, 'line_total')), 2);
        $discount = round(min($gross, max(0, $discount)), 2);
        $total = round($gross - $discount, 2);
        $cart = [
            'lines' => $lines, 'gross' => $gross, 'discount' => $discount, 'total' => $total,
            'vat' => $vatIncluded ? round($total - $total / 1.15, 2) : 0.0,
            'at' => now()->toIso8601String(),
        ];
        $open = $this->open((int) $station->id);
        if ($open && $lines !== [] && $this->phoneLeft($store, $open)) {
            DB::table('cashier_mirror_sessions')->where('id', $open->id)->update(['status' => 'released', 'updated_at' => now()]);
            $open = null;
        }
        if ($open) {
            DB::table('cashier_mirror_sessions')->where('id', $open->id)->update(['cart' => json_encode($cart, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        } else {
            DB::table('cashier_mirror_sessions')->insert([
                'store_id' => $store->id, 'station_id' => $station->id, 'status' => 'open',
                'cart' => json_encode($cart, JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return ['linked' => $this->linked((int) $station->id)];
    }

    /** The phone joined, saw no order and left: a new order must not open on it. */
    private function phoneLeft(Store $store, object $open): bool
    {
        $cart = $open->cart ? json_decode((string) $open->cart, true) : null;

        return $open->client_hash && empty($cart['lines'])
            && (! $open->last_seen_at || now()->diffInSeconds($open->last_seen_at, true) > self::GONE_SECONDS)
            && ! CashierReviewService::partnerShop($store);
    }

    /** The sale was saved: the customer's phone becomes his receipt, pager and loyalty card. */
    public function finish(Store $store, int $stationId, SaleReceipt $receipt, array $payload, ?array $loyalty, ?array $order): void
    {
        $station = DB::table('cashier_mirror_stations')->where('store_id', $store->id)->where('id', $stationId)->first();
        if (! $station) {
            return;
        }
        $open = $this->open((int) $station->id);
        if (! $open) {
            return;
        }
        $methods = ['cash' => 'كاش', 'network' => 'شبكة', 'transfer' => 'تحويل', 'apple_pay' => 'Apple Pay', 'credit' => 'آجل', 'other' => 'أخرى'];
        $self = app(CashierSelfOrderService::class);
        $result = [
            'number' => $payload['number'] ?? $receipt->number,
            'total' => (float) $receipt->total,
            'method' => $methods[$receipt->payment_method] ?? (string) $receipt->payment_method,
            'receipt_url' => $payload['url'] ?? null,
            'items' => collect($receipt->items ?? [])->map(fn ($i) => [
                'name' => (string) ($i['name'] ?? ''), 'quantity' => (int) ($i['quantity'] ?? 1), 'line_total' => (float) ($i['total'] ?? (($i['quantity'] ?? 1) * ($i['unit_price'] ?? 0))),
            ])->values()->all(),
            'order' => $order ? ['no' => $order['order_no'] ?? null, 'url' => $order['order_url'] ?? null, 'eta' => $order['eta_minutes'] ?? null] : null,
            'loyalty' => $loyalty ? $this->loyalty($store, $loyalty) : null,
            'self_order_url' => $self->available($store) ? $self->url($store) : null,
        ];
        DB::table('cashier_mirror_sessions')->where('id', $open->id)->update([
            'status' => 'paid', 'result' => json_encode($result, JSON_UNESCAPED_UNICODE),
            'sale_receipt_id' => $receipt->id, 'updated_at' => now(),
        ]);
    }

    private function loyalty(Store $store, array $loyalty): array
    {
        $program = app(CashierGrowthService::class)->program($store);

        return [
            'card_url' => $loyalty['card_url'] ?? null,
            'mode' => $program['mode'] ?? 'stamps',
            'stamps' => (int) ($loyalty['stamps'] ?? 0),
            'stamps_required' => (int) ($program['stamps_required'] ?? 10),
            'points' => (int) ($loyalty['points'] ?? 0),
            'reward_available' => (bool) ($loyalty['reward_available'] ?? false),
        ];
    }

    // ---------------- the customer's phone ----------------

    private function hash(string $key): string
    {
        return hash('sha256', 'mirror|'.$key);
    }

    /**
     * «اعرض طلبي»: this phone takes the counter. While another customer's order is open it waits its turn,
     * and connects by itself after he pays. $mine: «هذا طلبي أنا» (he changed phones) takes the order over.
     */
    public function join(object $station, string $key, bool $mine = false): array
    {
        $hash = $this->hash($key);
        DB::transaction(function () use ($station, $hash, $mine): void {
            // One phone at a time decides who holds the counter.
            DB::table('cashier_mirror_stations')->where('id', $station->id)->lockForUpdate()->first();
            $queue = ! $mine && $this->queues($station);
            $open = $this->open((int) $station->id);
            $other = $open && $open->client_hash && $open->client_hash !== $hash;
            if ($queue && (($other && $this->busy($open)) || (! $this->holds($open, $hash) && $this->someoneBefore($station, $hash)))) {
                $this->wait($station, $hash);

                return;
            }
            $this->waiting($station)->where('client_hash', $hash)->update(['status' => 'left', 'updated_at' => now()]);
            if ($open && ! $other) {
                DB::table('cashier_mirror_sessions')->where('id', $open->id)->update(['client_hash' => $hash, 'last_seen_at' => now()]);

                return;
            }
            if ($open) {
                // The phone that held this counter is told «released». Only the order's owner carries its cart on.
                DB::table('cashier_mirror_sessions')->where('id', $open->id)->update(['status' => 'released', 'updated_at' => now()]);
            }
            DB::table('cashier_mirror_sessions')->insert([
                'store_id' => $station->store_id, 'station_id' => $station->id, 'status' => 'open', 'client_hash' => $hash,
                'cart' => $open && ! $queue ? $open->cart : null, 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return $this->state($station, $key);
    }

    /** Partner shops keep the earlier behaviour: a newer scan takes the counter. */
    private function queues(object $station): bool
    {
        $store = Store::query()->find($station->store_id);

        return $store !== null && ! CashierReviewService::partnerShop($store);
    }

    private function holds(?object $open, string $hash): bool
    {
        return $open !== null && $open->client_hash === $hash;
    }

    /** Another customer is being served: his phone is looking, or his order was touched minutes ago. */
    private function busy(object $open): bool
    {
        $cart = $open->cart ? json_decode((string) $open->cart, true) : null;
        $seen = $open->last_seen_at ? now()->diffInSeconds($open->last_seen_at, true) : PHP_INT_MAX;
        if (empty($cart['lines'])) {
            return $seen <= self::LIVE_SECONDS;
        }

        return $seen <= self::GONE_SECONDS || now()->diffInSeconds($open->updated_at, true) <= self::ORDER_SECONDS;
    }

    private function waiting(object $station): \Illuminate\Database\Query\Builder
    {
        return DB::table('cashier_mirror_sessions')->where('station_id', $station->id)->where('status', 'waiting');
    }

    /** A phone that is still looking and scanned earlier goes first. */
    private function someoneBefore(object $station, string $hash): bool
    {
        $myId = $this->waiting($station)->where('client_hash', $hash)->max('id');

        return $this->waiting($station)->where('client_hash', '!=', $hash)->where('last_seen_at', '>=', now()->subSeconds(self::LIVE_SECONDS))
            ->when($myId, fn ($q) => $q->where('id', '<', $myId))->exists();
    }

    private function wait(object $station, string $hash): void
    {
        if ($this->waiting($station)->where('client_hash', $hash)->update(['last_seen_at' => now()]) === 0) {
            DB::table('cashier_mirror_sessions')->insert([
                'store_id' => $station->store_id, 'station_id' => $station->id, 'status' => 'waiting', 'client_hash' => $hash,
                'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** What this phone may see: its own open cart, or its paid result; never someone else's. */
    public function state(object $station, string $key): array
    {
        $mine = DB::table('cashier_mirror_sessions')->where('station_id', $station->id)->where('client_hash', $this->hash($key))
            ->where('status', '!=', 'left')->orderByDesc('id')->first();
        if (! $mine) {
            return ['status' => 'none'];
        }
        if ($mine->status === 'waiting') {
            // A page opened again long after is not in the queue any more.
            if (! $mine->last_seen_at || now()->diffInSeconds($mine->last_seen_at, true) > self::GONE_SECONDS) {
                DB::table('cashier_mirror_sessions')->where('id', $mine->id)->update(['status' => 'left', 'updated_at' => now()]);

                return $this->state($station, $key);
            }
            $open = $this->open((int) $station->id);
            $free = ! ($open && $open->client_hash && $this->busy($open)) && ! $this->someoneBefore($station, $mine->client_hash);
            if ($free) {
                return $this->join($station, $key);
            }
            $this->wait($station, $mine->client_hash);

            return ['status' => 'waiting'];
        }
        if ($mine->status === 'paid') {
            if (now()->diffInMinutes($mine->updated_at, true) > self::PAID_MINUTES) {
                return ['status' => 'expired'];
            }

            return ['status' => 'paid', 'result' => json_decode((string) $mine->result, true),
                // The counter handed the order over: the phone goes back to the start for the next one.
                'finished' => $mine->sale_receipt_id !== null
                    && SaleReceipt::query()->whereKey($mine->sale_receipt_id)->value('order_status') === 'collected'];
        }
        $open = $this->open((int) $station->id);
        if (! $open || (int) $open->id !== (int) $mine->id) {
            return ['status' => 'released'];
        }
        DB::table('cashier_mirror_sessions')->where('id', $mine->id)->update(['last_seen_at' => now()]);
        $cart = $mine->cart ? json_decode((string) $mine->cart, true) : null;

        return ['status' => 'open', 'cart' => $cart ?: ['lines' => [], 'gross' => 0, 'discount' => 0, 'total' => 0, 'vat' => 0]];
    }

    /** The A4 sheet of four stickers to print and cut, one counter per sheet. */
    public function stickerPdf(Store $store, object $station): string
    {
        $temp = storage_path('app/mpdf');
        if (! is_dir($temp)) {
            @mkdir($temp, 0775, true);
        }
        $pdf = new \Mpdf\Mpdf([
            'mode' => 'utf-8', 'format' => 'A4', 'tempDir' => $temp, 'default_font' => 'xbriyaz',
            'margin_left' => 10, 'margin_right' => 10, 'margin_top' => 8, 'margin_bottom' => 6,
        ]);
        $pdf->SetDirectionality('rtl');
        $pdf->SetTitle('شاشتك في جوالك — '.$station->name);
        $pdf->SetCreator('ZAD Sync');
        $url = $this->url($station);
        $storeName = e((string) $store->name_ar);
        $name = e((string) $station->name);
        $year = now()->year;
        // One sticker: 90 × 128 mm, cut along the dashed line. Four per A4 sheet.
        $row = fn (string $html, string $style, float $top) => '<tr><td style="text-align:center;padding-top:'.$top.'mm;'.$style.'">'.$html.'</td></tr>';
        $card = '<td style="width:50%;padding:2.5mm;vertical-align:top">'
            .'<table style="width:100%;border-collapse:separate"><tr><td style="height:128mm;vertical-align:middle;padding:3mm 5mm;border:0.35mm dashed #B5B9C4">'
            .'<table style="width:100%;border-collapse:collapse">'
            .$row('<span style="background-color:#0B1B3A;color:#FFFFFF"> &nbsp; '.$storeName.' &nbsp; </span>', 'font-size:11pt;font-weight:bold', 0)
            .$row('شاشتك في جوالك', 'font-size:27pt;font-weight:bold;color:#F6691E', 5)
            .$row('امسح الباركود وشوف طلبك وهو ينضاف', 'font-size:12pt;color:#14151C', 1.5)
            .$row('<barcode code="'.e($url).'" type="QR" size="1.7" error="M" disableborder="1" />', '', 5)
            .$row('وبعد الدفع: فاتورتك • رقم طلبك • بطاقة ولائك', 'font-size:10.5pt;color:#14151C', 4)
            .$row('بدون تطبيق ولا تسجيل — '.$name, 'font-size:8.5pt;color:#7A8090', 1.5)
            .$row('«شاشتك في جوالك»™ من زاد سينك ZAD Sync © '.$year, 'font-size:6.5pt;color:#9AA0AC', 5)
            .'</table></td></tr></table></td>';
        $pdf->WriteHTML('<table style="width:100%;border-collapse:collapse"><tr>'.$card.$card.'</tr><tr>'.$card.$card.'</tr></table>'
            .'<div style="text-align:center;font-size:8pt;color:#7A8090;margin-top:1mm">اطبع على ورق ستيكر A4 بالحجم الفعلي (100٪) وقصّ على الخط المنقّط. الملصق خاص بالكاشير «'.$name.'».</div>');

        return $pdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);
    }
}
