<?php

namespace App\Services\App;

use App\Models\CashierSelfOrder;
use App\Models\PartnerAccount;
use App\Models\SaleReceipt;
use App\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «تقييمات قوقل»: after collecting, the customer gives private stars and may open the shop's Google review page.
 * Google's rules: the Google button is the same for every customer whatever the stars, and nothing is given for it.
 */
class CashierReviewService
{
    /** An order may be rated for this long. */
    private const DAYS = 14;

    public function ready(): bool
    {
        static $ready = null;

        return $ready ??= Schema::hasTable('cashier_order_reviews') && Schema::hasColumn('stores', 'google_review_url');
    }

    /** Partner shops are outside this feature. */
    public function available(Store $store): bool
    {
        return $this->ready() && ! self::partnerShop($store);
    }

    public static function partnerShop(Store $store): bool
    {
        return Schema::hasTable('partner_accounts')
            && PartnerAccount::query()->where('productive_family_id', $store->productive_family_id)->exists();
    }

    /** The link as it is saved, or null when it is not a Google Maps / review link. */
    public static function cleanUrl(string $url): ?string
    {
        $url = trim($url);
        if (! preg_match('#^[a-z]+://#i', $url)) {
            $url = 'https://'.$url;
        }
        $p = parse_url($url);
        if (! is_array($p) || strtolower($p['scheme'] ?? '') !== 'https' || isset($p['user']) || isset($p['port'])
            || strlen($url) > 500 || preg_match('/[\s<>"\'\\\\]/', $url)) {
            return null;
        }
        $host = strtolower($p['host'] ?? '');
        $path = (string) ($p['path'] ?? '');
        $has = fn (string $prefix): bool => str_starts_with($path, $prefix) && strlen($path) > strlen($prefix);
        $ok = match (true) {
            in_array($host, ['g.page', 'maps.app.goo.gl', 'share.google'], true) => $has('/'),
            $host === 'goo.gl' => $has('/maps/'),
            $host === 'search.google.com' => str_starts_with($path, '/local/'),
            // Only the maps pages: google.com/url would forward the customer anywhere.
            preg_match('/^(www\.)?google\.(com|com\.sa)$/', $host) === 1 => $has('/maps/'),
            preg_match('/^maps\.google\.(com|com\.sa)$/', $host) === 1 => $has('/') || ! empty($p['query']),
            default => false,
        };

        return $ok ? $url : null;
    }

    public function save(Store $store, ?string $url): void
    {
        $store->forceFill(['google_review_url' => $url])->save();
    }

    /** The owner's page: the link, and what the customers said. */
    public function settings(Store $store): array
    {
        $rows = DB::table('cashier_order_reviews')->where('store_id', $store->id);
        $stars = (clone $rows)->whereNotNull('stars')->selectRaw('stars, count(*) as c')->groupBy('stars')->pluck('c', 'stars');
        $count = (int) $stars->sum();

        return [
            'url' => $store->google_review_url ?: null,
            'store_name' => (string) $store->name_ar,
            'count' => $count,
            'average' => $count ? round($stars->map(fn ($c, $s) => $c * $s)->sum() / $count, 1) : null,
            'stars' => collect([5, 4, 3, 2, 1])->map(fn (int $s) => ['stars' => $s, 'count' => (int) ($stars[$s] ?? 0)])->all(),
            'google_opened' => (clone $rows)->whereNotNull('google_opened_at')->count(),
            'latest' => (clone $rows)->whereNotNull('stars')->orderByDesc('updated_at')->orderByDesc('id')->limit(20)->get()
                ->map(fn ($r) => ['stars' => (int) $r->stars, 'order_no' => $r->order_no,
                    'at' => \Illuminate\Support\Carbon::parse($r->updated_at)->toISOString()])->all(),
        ];
    }

    /** What the customer's page needs, or null when this shop has no link. */
    public function page(?Store $store, ?string $token = null, array $items = []): ?array
    {
        if (! $store || ! $this->ready() || ! $store->google_review_url || ! $this->available($store)) {
            return null;
        }
        $names = collect($items)->pluck('name')->filter()->values();

        return [
            'store' => (string) $store->name_ar,
            'google' => (string) $store->google_review_url,
            'token' => $token,
            'item' => $names->count() === 1 ? (string) $names[0] : null,
            'stars' => $token ? (int) DB::table('cashier_order_reviews')->where('order_token', $token)->value('stars') : 0,
        ];
    }

    /** One order has one row: rating again changes the stars, it never adds a second rating. */
    public function record(string $token, ?int $stars, bool $google): void
    {
        abort_unless($this->ready(), 404);
        $receipt = SaleReceipt::query()->where('public_token', $token)->whereNotNull('order_no')->first();
        $order = $receipt ? null : CashierSelfOrder::query()->where('public_token', $token)->first();
        $done = $receipt ? in_array($receipt->order_status, ['ready', 'collected'], true)
            : ($order && ($order->ready_at !== null || $order->collected_at !== null));
        abort_unless($receipt || $order, 404);
        $store = Store::query()->findOrFail(($receipt ?? $order)->store_id);
        abort_unless($store->google_review_url && $this->available($store), 404);
        abort_unless($done, 422, 'التقييم يفتح بعد ما يجهز طلبك.');
        abort_if(($receipt->issued_at ?? $order->created_at)?->lt(now()->subDays(self::DAYS)), 422, 'انتهى وقت تقييم هذا الطلب.');

        $now = now();
        DB::table('cashier_order_reviews')->insertOrIgnore([
            'store_id' => $store->id, 'order_token' => $token, 'order_no' => $receipt->order_no ?? $order->number,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $change = array_filter(['stars' => $stars, 'google_opened_at' => $google ? $now : null], fn ($v) => $v !== null);
        if ($change) {
            DB::table('cashier_order_reviews')->where('order_token', $token)->update($change + ['updated_at' => $now]);
        }
    }
}
