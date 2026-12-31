<?php

namespace App\Services\App;

use App\Models\CashierStaff;
use App\Models\SaleReceipt;
use App\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Cashier Zad Pro growth tools: loyalty by the customer's phone number (stamps or
 * points, as the merchant chooses), sending the receipt from the store's own WhatsApp,
 * staff attendance taken when they open the cashier, expenses and monthly net profit.
 */
class CashierGrowthService
{
    public const TZ = 'Asia/Riyadh';

    /** Zad Sync support on WhatsApp, for the merchants and their staff. */
    public const SUPPORT_WHATSAPP = '966598990748';

    public const EXPENSE_CATEGORIES = [
        'rent' => 'إيجار', 'salaries' => 'رواتب', 'utilities' => 'كهرباء وماء ونت', 'gas' => 'غاز', 'supplies' => 'مستلزمات',
        'marketing' => 'تسويق', 'transport' => 'نقل وتوصيل', 'maintenance' => 'صيانة', 'other' => 'أخرى',
    ];

    private static ?bool $ready = null;

    public function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('cashier_loyalty_programs') && Schema::hasTable('cashier_expenses');
    }

    public static function supportWhatsapp(): string
    {
        $configured = preg_replace('/\D+/', '', (string) config('services.zad.support_whatsapp', config('zad_runtime.support_whatsapp', '')));

        return $configured !== '' ? $configured : self::SUPPORT_WHATSAPP;
    }

    /** 05XXXXXXXX, 5XXXXXXXX, +9665XXXXXXXX → 9665XXXXXXXX; null when it is not a Saudi mobile. */
    public static function normalizePhone(?string $phone): ?string
    {
        $d = preg_replace('/\D+/', '', (string) $phone);
        if ($d === '') {
            return null;
        }
        if (str_starts_with($d, '00')) {
            $d = substr($d, 2);
        }
        if (str_starts_with($d, '05') && strlen($d) === 10) {
            $d = '966'.substr($d, 1);
        } elseif (str_starts_with($d, '5') && strlen($d) === 9) {
            $d = '966'.$d;
        }

        return preg_match('/^9665\d{8}$/', $d) === 1 ? $d : null;
    }

    // ---------------------------------------------------------------- loyalty

    public function program(Store $store): array
    {
        $row = DB::table('cashier_loyalty_programs')->where('store_id', $store->id)->first();

        return [
            'active' => (bool) ($row->active ?? false),
            'mode' => $row->mode ?? 'stamps',
            'stamps_required' => (int) ($row->stamps_required ?? 10),
            'stamp_reward_value' => (float) ($row->stamp_reward_value ?? 10),
            'stamp_min_total' => (float) ($row->stamp_min_total ?? 0),
            'points_per_riyal' => (float) ($row->points_per_riyal ?? 1),
            'point_value' => (float) ($row->point_value ?? 0.05),
            'min_redeem_points' => (int) ($row->min_redeem_points ?? 100),
        ];
    }

    public function saveProgram(Store $store, array $data): array
    {
        $now = now();
        DB::table('cashier_loyalty_programs')->updateOrInsert(['store_id' => $store->id], $data + ['updated_at' => $now, 'created_at' => $now]);

        return $this->program($store);
    }

    /** The customer's balance, what it is worth now and whether a reward can be used. */
    public function lookup(Store $store, string $phone): array
    {
        $program = $this->program($store);
        $normalized = self::normalizePhone($phone);
        abort_if($normalized === null, 422, 'اكتب رقم جوال سعودي صحيح، مثل 05XXXXXXXX.');
        $member = DB::table('cashier_loyalty_members')->where('store_id', $store->id)->where('phone', $normalized)->first();

        return ['program' => $program, 'member' => $this->memberPayload($member, $program), 'phone' => $normalized];
    }

    private function memberPayload(?object $member, array $program): ?array
    {
        if (! $member) {
            return null;
        }
        $reward = $this->rewardFor($member, $program);

        return [
            'id' => (int) $member->id, 'name' => $member->name,
            'stamps' => (int) $member->stamps, 'points' => (int) $member->points,
            'visits' => (int) $member->visits, 'total_spent' => (float) $member->total_spent,
            'rewards_used' => (int) $member->rewards_used,
            'last_visit_at' => $member->last_visit_at ? Carbon::parse($member->last_visit_at)->toISOString() : null,
            'reward_available' => $reward > 0, 'reward_value' => $reward,
        ];
    }

    /** Discount the member can take now (0 if nothing yet). */
    private function rewardFor(object $member, array $program): float
    {
        if (! $program['active']) {
            return 0;
        }
        if ($program['mode'] === 'stamps') {
            return $program['stamps_required'] > 0 && $member->stamps >= $program['stamps_required'] ? $program['stamp_reward_value'] : 0;
        }

        return $member->points >= max(1, $program['min_redeem_points']) ? round($member->points * $program['point_value'], 2) : 0;
    }

    /** Reward a sale may take before it is issued: the discount and what it costs the member. */
    public function previewRedeem(Store $store, ?string $phone, float $subtotal): array
    {
        $program = $this->program($store);
        $normalized = self::normalizePhone($phone);
        abort_if($normalized === null, 422, 'اكتب رقم جوال العميل عشان يستخدم مكافأته.');
        $member = DB::table('cashier_loyalty_members')->where('store_id', $store->id)->where('phone', $normalized)->first();
        $reward = $member ? $this->rewardFor($member, $program) : 0;
        abort_if($reward <= 0, 422, 'العميل ما عنده مكافأة جاهزة.');
        $value = round(min($reward, $subtotal), 2);
        if ($program['mode'] === 'stamps') {
            return ['amount' => $value, 'stamps' => $program['stamps_required'], 'points' => 0];
        }
        // Points: use only what the discount needs (a cheaper bill keeps the rest).
        $points = (int) min($member->points, (int) ceil($value / max(0.0001, $program['point_value'])));

        return ['amount' => $value, 'stamps' => 0, 'points' => $points];
    }

    /**
     * After a direct sale with the customer's phone: take a used reward, then earn on what was paid.
     * Returns the member's new balance for the receipt message.
     */
    public function applySale(Store $store, SaleReceipt $receipt, ?array $redeem): ?array
    {
        if (! $this->ready()) {
            return null;
        }
        $program = $this->program($store);
        $phone = self::normalizePhone($receipt->customer_phone);
        if ($phone === null || (! $program['active'] && ! $redeem)) {
            return null;
        }
        try {
            return DB::transaction(function () use ($store, $receipt, $redeem, $program, $phone): ?array {
                $now = now();
                DB::table('cashier_loyalty_members')->insertOrIgnore([
                    'store_id' => $store->id, 'phone' => $phone, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $member = DB::table('cashier_loyalty_members')->where('store_id', $store->id)->where('phone', $phone)->lockForUpdate()->first();
                $stamps = (int) $member->stamps;
                $points = (int) $member->points;
                $rewards = (int) $member->rewards_used;
                if ($redeem) {
                    $stamps = max(0, $stamps - (int) $redeem['stamps']);
                    $points = max(0, $points - (int) $redeem['points']);
                    $rewards++;
                    DB::table('cashier_loyalty_moves')->insert(['store_id' => $store->id, 'member_id' => $member->id,
                        'sale_receipt_id' => $receipt->id, 'kind' => 'redeem', 'stamps' => -(int) $redeem['stamps'],
                        'points' => -(int) $redeem['points'], 'amount' => $redeem['amount'], 'created_at' => $now, 'updated_at' => $now]);
                }
                $paid = (float) $receipt->total;
                $earnStamps = $program['active'] && $program['mode'] === 'stamps' && $paid >= $program['stamp_min_total'] && $paid > 0 ? 1 : 0;
                $earnPoints = $program['active'] && $program['mode'] === 'points' ? (int) floor($paid * $program['points_per_riyal']) : 0;
                if ($earnStamps || $earnPoints) {
                    DB::table('cashier_loyalty_moves')->insert(['store_id' => $store->id, 'member_id' => $member->id,
                        'sale_receipt_id' => $receipt->id, 'kind' => 'earn', 'stamps' => $earnStamps, 'points' => $earnPoints,
                        'amount' => $paid, 'created_at' => $now, 'updated_at' => $now]);
                }
                DB::table('cashier_loyalty_members')->where('id', $member->id)->update([
                    'stamps' => $stamps + $earnStamps, 'points' => $points + $earnPoints, 'rewards_used' => $rewards,
                    'visits' => (int) $member->visits + 1, 'total_spent' => round((float) $member->total_spent + $paid, 2),
                    'name' => $member->name ?? ($receipt->customer_name ?: null),
                    'last_visit_at' => $now, 'updated_at' => $now,
                ]);

                return $this->memberPayload(DB::table('cashier_loyalty_members')->find($member->id), $program)
                    + ['earned_stamps' => $earnStamps, 'earned_points' => $earnPoints, 'redeemed' => $redeem['amount'] ?? 0];
            });
        } catch (\Throwable $e) {
            Log::warning('loyalty not updated for receipt', ['receipt' => $receipt->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    public function members(Store $store, ?string $search = null): array
    {
        $program = $this->program($store);
        $q = DB::table('cashier_loyalty_members')->where('store_id', $store->id);
        if ($search && ($digits = preg_replace('/\D+/', '', $search)) !== '') {
            $q->where('phone', 'like', '%'.ltrim($digits, '0').'%');
        } elseif ($search) {
            $q->where('name', 'like', '%'.$search.'%');
        }
        $rows = $q->orderByDesc('last_visit_at')->limit(300)->get();

        return [
            'program' => $program,
            'count' => DB::table('cashier_loyalty_members')->where('store_id', $store->id)->count(),
            'members' => $rows->map(fn ($m) => $this->memberPayload($m, $program) + ['phone' => '0'.substr($m->phone, 3)])->values()->all(),
        ];
    }

    /** Text for the WhatsApp message the cashier sends from the store's own WhatsApp. */
    public function whatsappMessage(Store $store, SaleReceipt $receipt, string $url, ?array $loyalty, ?string $orderUrl = null, ?string $courierUrl = null): ?array
    {
        $phone = self::normalizePhone($receipt->customer_phone);
        if ($phone === null) {
            return null;
        }
        $lines = [
            'أهلاً وسهلاً 🌟',
            'شكراً لزيارتك '.$receipt->store_name.'.',
            'فاتورتك رقم '.$receipt->number.' بمبلغ '.number_format((float) $receipt->total, 2).' ر.س:',
            $url,
        ];
        if ($loyalty) {
            $program = $this->program($store);
            if ($program['mode'] === 'stamps') {
                $left = max(0, $program['stamps_required'] - $loyalty['stamps']);
                $lines[] = $left === 0
                    ? 'مبروك! جمعت '.$program['stamps_required'].' أختام، مكافأتك جاهزة في زيارتك الجاية 🎁'
                    : 'أختامك: '.$loyalty['stamps'].' من '.$program['stamps_required'].'، باقي '.$left.' وتاخذ مكافأتك 🎁';
            } else {
                $lines[] = 'نقاطك: '.$loyalty['points'].' نقطة (تساوي '.number_format($loyalty['points'] * $program['point_value'], 2).' ر.س) 🎁';
            }
            if (! empty($loyalty['card_url'])) {
                $lines[] = 'بطاقة ولائك (احفظها في جوالك): '.$loyalty['card_url'];
            }
        }
        if ($courierUrl) {
            $lines[] = 'تابع المندوب، ورمز الاستلام يطلع لك هنا: '.$courierUrl;
        }
        if ($orderUrl) {
            $lines[] = 'تابع طلبك رقم '.$receipt->order_no.' ونبلغك أول ما يجهز: '.$orderUrl;
        }

        return ['phone' => $phone, 'text' => implode("\n", $lines), 'url' => 'https://wa.me/'.$phone.'?text='.rawurlencode(implode("\n", $lines))];
    }

    // ---------------------------------------------------------------- attendance

    /** An employee opened the cashier: start her day if it is not started. The owner is not tracked. */
    public function checkIn(CashierStaff $staff, ?int $deviceId, string $source): void
    {
        if (! $this->ready() || $staff->isOwner()) {
            return;
        }
        try {
            $open = DB::table('cashier_attendance')->where('staff_id', $staff->id)->whereNull('check_out_at')
                ->where('check_in_at', '>', now()->subHours(16))->exists();
            if (! $open) {
                DB::table('cashier_attendance')->insert([
                    'store_id' => $staff->store_id, 'staff_id' => $staff->id, 'device_id' => $deviceId, 'source' => $source,
                    'check_in_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('attendance check-in failed', ['staff' => $staff->id, 'error' => $e->getMessage()]);
        }
    }

    public function checkOut(?int $staffId, string $by): void
    {
        if (! $staffId || ! $this->ready()) {
            return;
        }
        DB::table('cashier_attendance')->where('staff_id', $staffId)->whereNull('check_out_at')
            ->update(['check_out_at' => now(), 'check_out_by' => $by, 'updated_at' => now()]);
    }

    /** Days left open (no lock, no shift close) end at the employee's last activity. */
    public function closeStale(): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $rows = DB::table('cashier_attendance as a')->join('cashier_staff as s', 's.id', '=', 'a.staff_id')
            ->whereNull('a.check_out_at')->where('a.check_in_at', '<', now()->subHours(16))
            ->select('a.id', 'a.check_in_at', 's.last_seen_at')->get();
        foreach ($rows as $r) {
            $in = Carbon::parse($r->check_in_at);
            $seen = $r->last_seen_at ? Carbon::parse($r->last_seen_at) : null;
            $out = $seen && $seen->gt($in) && $seen->lt($in->copy()->addHours(16)) ? $seen : $in->copy()->addHours(8);
            DB::table('cashier_attendance')->where('id', $r->id)->update(['check_out_at' => $out, 'check_out_by' => 'auto', 'updated_at' => now()]);
        }

        return $rows->count();
    }

    public function attendance(Store $store, int $days): array
    {
        $from = now(self::TZ)->startOfDay()->subDays(max(0, $days - 1))->utc();
        $rows = DB::table('cashier_attendance as a')->join('cashier_staff as s', 's.id', '=', 'a.staff_id')
            ->where('a.store_id', $store->id)->where('a.check_in_at', '>=', $from)
            ->orderByDesc('a.check_in_at')->select('a.*', 's.name as staff_name', 's.color')->limit(1000)->get();
        $records = $rows->map(function ($r): array {
            $in = Carbon::parse($r->check_in_at);
            $out = $r->check_out_at ? Carbon::parse($r->check_out_at) : null;

            return [
                'id' => (int) $r->id, 'staff_id' => (int) $r->staff_id, 'staff_name' => $r->staff_name, 'color' => $r->color,
                'check_in_at' => $in->toISOString(), 'check_out_at' => $out?->toISOString(), 'check_out_by' => $r->check_out_by,
                'open' => $out === null, 'minutes' => (int) round($in->diffInMinutes($out ?? now())),
            ];
        });

        return [
            'days' => $days,
            'by_staff' => $records->groupBy('staff_id')->map(fn ($g) => [
                'staff_id' => $g->first()['staff_id'], 'staff_name' => $g->first()['staff_name'], 'color' => $g->first()['color'],
                'days' => $g->map(fn ($r) => Carbon::parse($r['check_in_at'])->timezone(self::TZ)->toDateString())->unique()->count(),
                'minutes' => $g->sum('minutes'), 'present_now' => $g->contains('open', true),
            ])->values()->all(),
            'records' => $records->values()->all(),
        ];
    }

    // ---------------------------------------------------------------- expenses & profit

    public function expenses(Store $store, string $month): array
    {
        [$start, $end] = $this->monthRange($month);
        $from = $start->toDateString();
        $to = $end->toDateString();
        $periods = Schema::hasColumn('cashier_expenses', 'period_from');
        $rows = DB::table('cashier_expenses')->where('store_id', $store->id)
            ->where(function ($q) use ($from, $to, $periods): void {
                if (! $periods) {
                    $q->whereBetween('spent_on', [$from, $to]);

                    return;
                }
                // With a period: every month it touches. Without: the month it was paid.
                $q->where(fn ($w) => $w->whereNull('period_to')->whereBetween('spent_on', [$from, $to]))
                    ->orWhere(fn ($w) => $w->whereNotNull('period_to')->whereDate('period_from', '<=', $to)->whereDate('period_to', '>=', $from));
            })->orderByDesc('spent_on')->orderByDesc('id')->get()
            ->map(function ($e) use ($from, $to) {
                $e->share = $this->shareWithin($e, $from, $to);

                return $e;
            });

        return [
            'month' => $month,
            'total' => round((float) $rows->sum('share'), 2),
            'by_category' => $rows->groupBy('category')->map(fn ($g, $k) => [
                'category' => $k, 'label' => self::EXPENSE_CATEGORIES[$k] ?? $k, 'total' => round((float) $g->sum('share'), 2),
            ])->values()->all(),
            'items' => $rows->map(fn ($e) => [
                'id' => (int) $e->id, 'category' => $e->category, 'label' => self::EXPENSE_CATEGORIES[$e->category] ?? $e->category,
                'amount' => (float) $e->amount, 'spent_on' => $e->spent_on, 'method' => $e->method, 'note' => $e->note,
                'share' => (float) $e->share, 'period_from' => $e->period_from ?? null, 'period_to' => $e->period_to ?? null,
            ])->values()->all(),
            'categories' => self::EXPENSE_CATEGORIES,
        ];
    }

    /** The part of an expense that belongs to the days between two dates (both included). */
    private function shareWithin(object $expense, string $from, string $to): float
    {
        if (empty($expense->period_from) || empty($expense->period_to)) {
            return (float) $expense->amount;
        }
        $start = Carbon::parse(substr((string) $expense->period_from, 0, 10));
        $end = Carbon::parse(substr((string) $expense->period_to, 0, 10));
        $days = (int) $start->diffInDays($end) + 1;
        $first = $start->max(Carbon::parse($from));
        $last = $end->min(Carbon::parse($to));
        $inside = $first->greaterThan($last) ? 0 : (int) $first->diffInDays($last) + 1;

        return $days > 0 ? round((float) $expense->amount * $inside / $days, 2) : 0.0;
    }

    /**
     * Net profit for a month: sales without VAT, minus returns, Zad's commission on
     * online orders, the cost of what was sold (from product recipes) and expenses.
     */
    public function profit(Store $store, string $month): array
    {
        [$start, $end] = $this->monthRange($month);
        $from = $start->copy()->utc();
        $to = $end->copy()->endOfDay()->utc();
        $receipts = SaleReceipt::query()->where('store_id', $store->id)->whereBetween('issued_at', [$from, $to])->get();
        $direct = $receipts->where('sale_type', '!=', SaleReceipt::TYPE_PLATFORM);
        $online = $receipts->where('sale_type', SaleReceipt::TYPE_PLATFORM);

        $directSales = round((float) $direct->sum(fn ($r) => (float) $r->total - (float) ($r->vat_amount ?? 0)), 2);
        $onlineSales = round((float) $online->sum(fn ($r) => (float) $r->subtotal - (float) $r->discount), 2);
        $returns = Schema::hasTable('sale_returns')
            ? round((float) DB::table('sale_returns')->where('store_id', $store->id)->whereBetween('issued_at', [$from, $to])
                ->sum(DB::raw('total - vat_amount')), 2)
            : 0.0;
        $commission = 0.0;
        $orderIds = $online->pluck('order_id')->filter()->all();
        if ($orderIds !== [] && Schema::hasTable('order_commissions')) {
            $commission = round((float) DB::table('order_commissions')->whereIn('order_id', $orderIds)
                ->where('beneficiary_type', 'platform')->sum('commission_amount'), 2);
        }

        $costs = app(CashierPricingService::class)->costs($store->id);
        $cogs = 0.0;
        $uncosted = 0;
        foreach ($receipts as $r) {
            foreach ((array) $r->items as $item) {
                $pid = (int) ($item['product_id'] ?? 0);
                if ($pid <= 0) {
                    $uncosted++;
                    continue;
                }
                $cost = CashierPricingService::itemCost($item, $costs);
                if ($cost === null) {
                    $uncosted++;
                    continue;
                }
                $cogs += $cost * (float) ($item['quantity'] ?? 0);
            }
        }
        $cogs = round($cogs, 2);
        $expenses = $this->expenses($store, $month);
        $purchases = Schema::hasTable('cashier_purchases')
            ? round((float) DB::table('cashier_purchases')->where('store_id', $store->id)->where('status', 'received')
                ->whereBetween('received_at', [$from, $to])->sum('total'), 2)
            : 0.0;
        $revenue = round($directSales + $onlineSales - $returns, 2);
        $gross = round($revenue - $commission - $cogs, 2);
        // Materials spent on units that never came out: a loss the sold-goods cost does not include.
        $waste = app(CashierWasteService::class)->cost($store, $from, $to);
        $net = round($gross - $expenses['total'] - $waste, 2);

        return [
            'month' => $month,
            'direct_sales' => $directSales,
            'online_sales' => $onlineSales,
            'returns' => $returns,
            'revenue' => $revenue,
            'zad_commission' => $commission,
            'cost_of_goods' => $cogs,
            'uncosted_lines' => $uncosted,
            'gross_profit' => $gross,
            'expenses' => $expenses['total'],
            'expenses_by_category' => $expenses['by_category'],
            'waste_cost' => $waste,
            'net_profit' => $net,
            'margin' => $revenue > 0 ? round($net / $revenue * 100, 1) : null,
            'purchases' => $purchases,
            'invoices' => $receipts->count(),
        ];
    }

    /** @return array{0: Carbon, 1: Carbon} first and last day of the month, Riyadh time */
    private function monthRange(string $month): array
    {
        $start = Carbon::createFromFormat('Y-m-d', $month.'-01', self::TZ)->startOfDay();

        return [$start, $start->copy()->endOfMonth()->startOfDay()];
    }
}
