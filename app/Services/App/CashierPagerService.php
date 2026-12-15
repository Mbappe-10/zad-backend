<?php

namespace App\Services\App;

use App\Models\SaleReceipt;
use App\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Pager replacement: a counter sale gets the day's next order number; the customer follows it
 * on /o/{receipt token} and his phone rings when the cashier marks it ready.
 * Digital loyalty card: /l/{card token} for each member, /j/{join token} for each store.
 */
class CashierPagerService
{
    private static ?bool $ready = null;

    /** The ring the customer's phone plays when his order is ready; the owner picks one. */
    public const TONES = [
        'classic' => 'بيجر كلاسيكي',
        'loud_bell' => 'جرس عالي',
        'loud_alarm' => 'إنذار قوي (للمحلات الزحمة)',
        'dingdong' => 'دينق دونق',
        'counter_bell' => 'جرس الكاونتر',
        'chime' => 'نغمة صاعدة',
        'siren' => 'صفّارة',
        'digital' => 'ساعة رقمية',
        'soft' => 'هادئة',
    ];

    public function tone(?Store $store): string
    {
        static $hasColumn = null;
        $hasColumn ??= Schema::hasColumn('stores', 'pager_tone');
        $tone = $store && $hasColumn ? (string) ($store->pager_tone ?? '') : '';

        return array_key_exists($tone, self::TONES) ? $tone : 'classic';
    }

    public function tonesUrl(?string $tone = null): string
    {
        return rtrim((string) config('app.url'), '/').'/pager/tones'.($tone ? '?t='.$tone : '');
    }

    /** Settings for the owner's "رنة البيجر" page. */
    public function toneSettings(Store $store): array
    {
        return [
            'tone' => $this->tone($store),
            'tones' => collect(self::TONES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'preview_url' => $this->tonesUrl(),
        ];
    }

    public function ready(): bool
    {
        return self::$ready ??= Schema::hasColumn('sale_receipts', 'order_no');
    }

    /** Give the receipt the day's next order number (Riyadh day, per store). */
    public function startOrder(Store $store, SaleReceipt $receipt, int $etaMinutes): SaleReceipt
    {
        return DB::transaction(function () use ($store, $receipt, $etaMinutes): SaleReceipt {
            Store::query()->whereKey($store->id)->lockForUpdate()->first();
            $dayStart = now('Asia/Riyadh')->startOfDay()->utc();
            $last = (int) SaleReceipt::query()->where('store_id', $store->id)->whereNotNull('order_no')
                ->where('issued_at', '>=', $dayStart)->max('order_no');
            $receipt->forceFill([
                'order_no' => $last + 1, 'order_status' => 'preparing',
                'order_eta_minutes' => max(1, min(180, $etaMinutes)),
            ])->save();

            return $receipt;
        });
    }

    public function orderUrl(SaleReceipt $receipt): string
    {
        return rtrim((string) config('app.url'), '/').'/o/'.$receipt->public_token;
    }

    public function orderPayload(SaleReceipt $r): array
    {
        $eta = $r->issued_at?->copy()->addMinutes((int) ($r->order_eta_minutes ?? 0));

        return [
            'id' => $r->id, 'order_no' => $r->order_no, 'status' => $r->order_status,
            'number' => $r->number, 'total' => (float) $r->total,
            'items' => collect((array) $r->items)->map(fn ($i) => ['name' => $i['name'] ?? '', 'quantity' => $i['quantity'] ?? 1])->values(),
            'issued_at' => $r->issued_at?->toISOString(), 'eta_at' => $eta?->toISOString(),
            'eta_minutes' => $r->order_eta_minutes,
            'ready_at' => $r->order_ready_at ? \Illuminate\Support\Carbon::parse($r->order_ready_at)->toISOString() : null,
            'order_url' => $this->orderUrl($r), 'store_name' => $r->store_name,
        ];
    }

    /** Today's open orders for the kitchen/counter screen. */
    public function live(Store $store): array
    {
        $since = now()->subHours(14);
        $rows = SaleReceipt::query()->where('store_id', $store->id)->whereIn('order_status', ['preparing', 'ready'])
            ->where('issued_at', '>=', $since)->orderBy('order_no')->limit(200)->get();

        // The counter also gets the customer's phone, for the "ready" WhatsApp message.
        // The public order page uses orderPayload() alone, so the phone never shows there.
        $withPhone = fn ($r) => $this->orderPayload($r) + ['customer_phone' => $r->customer_phone ?: null];

        return [
            'preparing' => $rows->where('order_status', 'preparing')->map($withPhone)->values(),
            'ready' => $rows->where('order_status', 'ready')->map($withPhone)->values(),
        ];
    }

    public function setStatus(Store $store, SaleReceipt $receipt, string $status): SaleReceipt
    {
        abort_unless($receipt->store_id === $store->id && $receipt->order_no !== null, 404);
        $receipt->forceFill([
            'order_status' => $status,
            'order_ready_at' => $status === 'ready' ? now() : $receipt->order_ready_at,
            'order_collected_at' => $status === 'collected' ? now() : null,
        ])->save();

        return $receipt;
    }

    // ---------------------------------------------------------------- loyalty card

    public function cardToken(int $memberId): string
    {
        $token = DB::table('cashier_loyalty_members')->where('id', $memberId)->value('card_token');
        if (! $token) {
            $token = Str::random(24);
            DB::table('cashier_loyalty_members')->where('id', $memberId)->update(['card_token' => $token]);
        }

        return $token;
    }

    public function cardUrl(string $token): string
    {
        return rtrim((string) config('app.url'), '/').'/l/'.$token;
    }

    public function joinToken(Store $store): string
    {
        $row = DB::table('cashier_loyalty_programs')->where('store_id', $store->id)->first();
        if ($row && $row->join_token) {
            return $row->join_token;
        }
        $token = Str::random(16);
        DB::table('cashier_loyalty_programs')->updateOrInsert(['store_id' => $store->id], ['join_token' => $token, 'updated_at' => now(), 'created_at' => $row->created_at ?? now()]);

        return $token;
    }

    public function joinUrl(Store $store): string
    {
        return rtrim((string) config('app.url'), '/').'/j/'.$this->joinToken($store);
    }

    public function storeLogo(Store $store): ?string
    {
        $path = $store->logo_path ?? null;
        if (! $path) {
            return null;
        }

        return str_starts_with($path, 'http') ? $path : Storage::disk('public')->url(ltrim($path, '/'));
    }

    /** Everything the card page shows. */
    public function card(string $token): array
    {
        $m = DB::table('cashier_loyalty_members')->where('card_token', $token)->first();
        abort_unless($m, 404);
        $store = Store::query()->findOrFail($m->store_id);
        $program = app(CashierGrowthService::class)->program($store);
        $color = DB::table('cashier_loyalty_programs')->where('store_id', $store->id)->value('card_color') ?: '#F6691E';

        return [
            'store' => ['name' => $store->name_ar, 'logo' => $this->storeLogo($store)],
            'program' => $program, 'color' => $color,
            'member' => ['stamps' => (int) $m->stamps, 'points' => (int) $m->points, 'visits' => (int) $m->visits,
                'phone' => '05•••••'.substr($m->phone, -3), 'name' => $m->name],
            'url' => $this->cardUrl($token),
        ];
    }

    public function memberByCard(Store $store, string $token): ?object
    {
        $token = trim(preg_replace('#^.*/l/#', '', $token));

        return DB::table('cashier_loyalty_members')->where('store_id', $store->id)->where('card_token', $token)->first();
    }
}
