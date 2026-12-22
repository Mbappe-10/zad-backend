<?php

namespace App\Services\App\ZadAi;

use App\Jobs\Notifications\PrepareNotificationCampaignJob;
use App\Models\AppProfile;
use App\Models\NotificationCampaign;
use App\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * «زاد AI» speaks first: the 9 AM brief, the Saturday weekly report and «عين المالك» alerts
 * (shift closed, a bill without photo or tax QR, many returns or discounts by one employee).
 * Every message goes ONLY to the owner accounts of that store, once (dedupe key), as an in-app
 * notification plus a phone push. It reads; it never changes sales, bills or shifts.
 */
final class ZadAiWatch
{
    /** Owner accounts of a store (the productive family / partner / standalone owner). */
    public static function ownerUserIds(Store $store): array
    {
        if (! $store->productive_family_id) {
            return [];
        }

        return AppProfile::query()->where('productive_family_id', $store->productive_family_id)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Sends once per dedupe key. Returns true when sent now. */
    public static function notifyOwner(Store $store, string $kind, string $key, string $title, string $body, string $question = ''): bool
    {
        $title = Str::limit($title, 170, '…');
        $body = Str::limit($body, 590, '…');
        try {
            $inserted = DB::table('zad_ai_alerts')->insertOrIgnore([
                'store_id' => $store->id, 'kind' => $kind, 'dedupe_key' => Str::limit($key, 118, ''), 'title' => $title, 'body' => $body,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if (! $inserted) {
                return false;
            }
            $owners = self::ownerUserIds($store);
            if ($owners === []) {
                return true;
            }
            $url = '/family/cashier/zad-ai'.($question !== '' ? '?q='.rawurlencode($question) : '');
            $campaign = NotificationCampaign::query()->create([
                'type' => 'transactional', 'locale' => 'ar', 'title' => $title, 'body' => $body, 'channel' => 'both',
                'audience' => 'selected', 'audience_ids' => $owners, 'action_url' => $url,
                'data' => ['source' => 'zad_ai', 'kind' => $kind, 'store_id' => (string) $store->id],
                'status' => 'queued', 'queued_at' => now(), 'idempotency_key' => (string) Str::uuid(),
            ]);
            PrepareNotificationCampaignJob::dispatch($campaign->id)->onQueue((string) config('notifications.queue', 'notifications'));

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    private static function stores(array $ids): iterable
    {
        return Store::query()->whereIn('id', array_values(array_unique($ids)))->get();
    }

    /** Stores with paid sales in a window. */
    private static function activeStoreIds(Carbon $from, Carbon $to): array
    {
        return DB::table('sale_receipts')->where('status', 'paid')->whereBetween('issued_at', [$from->copy()->utc(), $to->copy()->utc()])
            ->distinct()->pluck('store_id')->map(fn ($x) => (int) $x)->all();
    }

    /** ☀️ Every day 9 AM Riyadh: yesterday in two lines. */
    public static function morning(?Carbon $now = null): int
    {
        $now = ($now ?? now())->copy()->setTimezone(ZadAiLanguage::TZ);
        $y = $now->copy()->subDay();
        $sent = 0;
        foreach (self::stores(self::activeStoreIds($y->copy()->startOfDay(), $y->copy()->endOfDay())) as $store) {
            if (! ZadAiSettings::get($store->id)['morning_enabled']) {
                continue;
            }
            $r = new ZadAiReports((int) $store->id);
            $s = $r->summary($y->copy()->startOfDay(), $y->copy()->endOfDay());
            $prev = $r->summary($y->copy()->subDays(7)->startOfDay(), $y->copy()->subDays(7)->endOfDay());
            $top = $r->productLines($y->copy()->startOfDay(), $y->copy()->endOfDay())[0] ?? null;
            $stale = collect($r->unsold($now->copy()->subDays(2)->startOfDay(), $now->copy()->endOfDay()))->filter(fn ($p) => ($p['days_since'] ?? 0) >= 3)->first();
            $change = ZadAiService::pct($s['total'], $prev['total']);
            $parts = ['أمس بعت '.ZadAiService::money($s['total']).($change ? ' ('.$change.' عن نفس اليوم الأسبوع اللي قبله)' : '').' من '.$s['count'].' طلب'];
            if ($top) {
                $parts[] = 'الأكثر: '.$top['name'];
            }
            if ($stale) {
                $parts[] = '«'.$stale['name'].'» ما انباع من '.$stale['days_since'].' أيام';
            }
            if (self::notifyOwner($store, 'morning', 'morning|'.$store->id.'|'.$now->toDateString(), 'صباح الخير ☀️ ملخص أمس', implode(' · ', $parts), 'مبيعات أمس')) {
                $sent++;
            }
        }

        return $sent;
    }

    /** 📅 Saturday 9:15 AM: last week (Sun–Sat) ready, opens the report in Zad AI. */
    public static function weekly(?Carbon $now = null): int
    {
        $now = ($now ?? now())->copy()->setTimezone(ZadAiLanguage::TZ);
        $start = $now->copy()->startOfWeek(Carbon::SUNDAY)->subWeek();
        $end = $start->copy()->addDays(6)->endOfDay();
        $sent = 0;
        foreach (self::stores(self::activeStoreIds($start, $end)) as $store) {
            if (! ZadAiSettings::get($store->id)['weekly_enabled']) {
                continue;
            }
            $r = new ZadAiReports((int) $store->id);
            $s = $r->summary($start, $end);
            $p = $r->summary($start->copy()->subWeek(), $end->copy()->subWeek());
            $change = ZadAiService::pct($s['total'], $p['total']);
            $body = 'مبيعات الأسبوع اللي فات '.ZadAiService::money($s['total']).($change ? ' ('.$change.')' : '').' من '.$s['count'].' طلب. اضغط تشوف التقرير وتحمّله PDF.';
            if (self::notifyOwner($store, 'weekly', 'weekly|'.$store->id.'|'.$start->toDateString(), '📅 تقرير الأسبوع جاهز', $body, 'تقرير الأسبوع اللي فات')) {
                $sent++;
            }
        }

        return $sent;
    }

    /** 👁 Every 15 minutes: «عين المالك». */
    public static function scan(?Carbon $now = null): int
    {
        $now = ($now ?? now())->copy()->setTimezone(ZadAiLanguage::TZ);
        $since = $now->copy()->subHours(2);
        $sent = 0;
        $enabled = fn (int $storeId) => ZadAiSettings::get($storeId)['alerts_enabled'];

        $sent += self::chatExpiry($now);

        // 1) Every shift closed: expected vs counted cash.
        if (Schema::hasTable('cashier_shifts')) {
            foreach (DB::table('cashier_shifts')->whereNotNull('closed_at')->where('closed_at', '>=', $since->copy()->utc())->get() as $sh) {
                $store = Store::query()->find($sh->store_id);
                if (! $store || ! $enabled((int) $store->id)) {
                    continue;
                }
                $sum = json_decode((string) $sh->summary, true) ?: [];
                $expected = (float) ($sh->expected_cash ?? $sum['expected_cash'] ?? 0);
                $counted = (float) ($sh->counted_cash ?? $sum['counted_cash'] ?? 0);
                $diff = round((float) ($sum['difference'] ?? ($counted - $expected)), 2);
                $who = $sh->staff_name ?: 'الكاشير';
                $body = 'الكاش المفروض '.ZadAiService::money($expected).' · المسلّم '.ZadAiService::money($counted)
                    .' · '.(abs($diff) < 1 ? 'مطابق ✓' : 'الفرق '.($diff > 0 ? '+' : '−').ZadAiService::money(abs($diff)));
                if (self::notifyOwner($store, 'shift', 'shift|'.$sh->id, (abs($diff) >= 1 ? '⚠️ ' : '✅ ').'إقفال وردية '.$who, $body, 'الكاشيرات اليوم')) {
                    $sent++;
                }
            }
        }

        // 2) A bill recorded by an employee without photo, without the tax QR, or from the album.
        if (Schema::hasTable('cashier_bills')) {
            foreach (DB::table('cashier_bills')->whereNotNull('created_by_staff_id')->where('created_at', '>=', $since->copy()->utc())->get() as $b) {
                $issues = [];
                if (! $b->photo_path) {
                    $issues[] = 'بدون صورة';
                }
                if (! $b->qr_read) {
                    $issues[] = 'بدون باركود ضريبي مقروء';
                }
                if ($b->captured_via === 'gallery') {
                    $issues[] = 'مرفوعة من الألبوم مو من الكاميرا';
                }
                if ($issues === [] || ! $enabled((int) $b->store_id) || ! ($store = Store::query()->find($b->store_id))) {
                    continue;
                }
                $title = '👁 فاتورة '.($b->kind === 'expense' ? 'مصروفات' : 'مشتريات').' '.ZadAiService::money((float) $b->total).' من '.($b->created_by_name ?: 'موظف');
                if (self::notifyOwner($store, 'bill', 'bill|'.$b->id, $title, ($b->supplier_name ? $b->supplier_name.': ' : '').implode('، ', $issues).'. راجعها من «فواتير المشتريات».', 'مشتريات اليوم')) {
                    $sent++;
                }
            }
        }

        // 3) Many returns or high discounts by one employee today.
        $dayStart = $now->copy()->startOfDay();
        if (Schema::hasTable('sale_returns')) {
            $rows = DB::table('sale_returns')->where('issued_at', '>=', $dayStart->copy()->utc())->whereNotNull('cashier_staff_id')
                ->select('store_id', 'cashier_staff_id', DB::raw('MAX(staff_name) as name'), DB::raw('COUNT(*) as n'), DB::raw('SUM(total) as amount'))
                ->groupBy('store_id', 'cashier_staff_id')->havingRaw('COUNT(*) >= 3')->get();
            foreach ($rows as $x) {
                if (! $enabled((int) $x->store_id) || ! ($store = Store::query()->find($x->store_id))) {
                    continue;
                }
                if (self::notifyOwner($store, 'returns', 'returns|'.$x->store_id.'|'.$x->cashier_staff_id.'|'.$dayStart->toDateString(),
                    '👁 '.($x->name ?: 'موظف').' سوّى '.$x->n.' مرتجعات اليوم', 'مبلغها '.ZadAiService::money((float) $x->amount).'. راجع الأسباب.', 'المرتجعات اليوم')) {
                    $sent++;
                }
            }
        }
        $disc = DB::table('sale_receipts')->where('status', 'paid')->where('issued_at', '>=', $dayStart->copy()->utc())->whereNotNull('cashier_staff_id')
            ->select('store_id', 'cashier_staff_id', DB::raw('MAX(staff_name) as name'), DB::raw('SUM(discount + line_discount) as d'), DB::raw('SUM(subtotal + line_discount) as g'))
            ->groupBy('store_id', 'cashier_staff_id')->get();
        foreach ($disc as $x) {
            $g = (float) $x->g;
            $d = (float) $x->d;
            if ($g < 100 || $d / max($g, 1) < 0.15 || ! $enabled((int) $x->store_id) || ! ($store = Store::query()->find($x->store_id))) {
                continue;
            }
            if (self::notifyOwner($store, 'discount', 'disc|'.$x->store_id.'|'.$x->cashier_staff_id.'|'.$dayStart->toDateString(),
                '👁 خصومات '.($x->name ?: 'موظف').' اليوم '.round($d / $g * 100).'٪', 'خصم '.ZadAiService::money($d).' من مبيعات '.ZadAiService::money($g).'. أعلى من العادة.', 'الكاشيرات اليوم')) {
                $sent++;
            }
        }

        return $sent;
    }

    /** ⏳ The owner's chat with a report in it is deleted within the hour: one reminder a day. */
    public static function chatExpiry(?Carbon $now = null): int
    {
        $now = ($now ?? now())->copy();
        $sent = 0;
        $rows = DB::table('zad_ai_messages')->where('staff_key', 'owner')->where('role', 'assistant')
            ->whereBetween('created_at', [$now->copy()->subHours(ZadAiService::KEEP_HOURS)->utc(), $now->copy()->subHours(ZadAiService::KEEP_HOURS - 1)->utc()])
            ->get(['store_id', 'answer']);
        foreach ($rows->groupBy('store_id') as $storeId => $group) {
            $hasReport = $group->contains(fn ($m) => (json_decode((string) $m->answer, true)['pdf'] ?? false) === true);
            if (! $hasReport || ! ($store = Store::query()->find($storeId))) {
                continue;
            }
            if (self::notifyOwner($store, 'expiry', 'expiry|'.$storeId.'|'.$now->copy()->setTimezone(ZadAiLanguage::TZ)->toDateString(),
                '⏳ تقارير زاد AI بتنحذف خلال ساعة', 'فيه تقارير في دردشة زاد AI عمرها قرب ٢٤ ساعة. حمّلها PDF أو أرسلها لنفسك واتساب قبل ما تنحذف.')) {
                $sent++;
            }
        }

        return $sent;
    }

    /** Alerts of ONE store in the last N days, newest first. */
    public static function recent(int $storeId, int $days = 7): array
    {
        return DB::table('zad_ai_alerts')->where('store_id', $storeId)->where('created_at', '>=', now()->subDays($days))
            ->orderByDesc('id')->limit(40)->get()->map(fn ($a) => [
                'kind' => $a->kind, 'title' => $a->title, 'body' => $a->body,
                'at' => Carbon::parse($a->created_at, 'UTC')->setTimezone(ZadAiLanguage::TZ)->format('j/n H:i'),
            ])->all();
    }

    public static function purge(): void
    {
        DB::table('zad_ai_alerts')->where('created_at', '<', now()->subDays(30))->delete();
        DB::table('zad_ai_access_log')->where('created_at', '<', now()->subDays(90))->delete();
    }
}
