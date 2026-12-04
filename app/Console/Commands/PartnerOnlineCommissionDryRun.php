<?php

namespace App\Console\Commands;

use App\Models\PartnerAccount;
use App\Services\Partners\PartnerAccountService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * READ-ONLY report (ONLINE-040): orders of a partner's store that were settled before the fix, i.e. with the
 * direct families' commission instead of the partner's ZAD Sync rate. It writes nothing and proposes nothing
 * automatically: the rate agreed at the time of each order must be checked by the owner before any correction.
 */
class PartnerOnlineCommissionDryRun extends Command
{
    protected $signature = 'partners:online-commission-dry-run {--json : Print JSON instead of a table}';

    protected $description = 'Report partner-store orders settled with the direct-family commission (no changes).';

    public function handle(PartnerAccountService $partners): int
    {
        $partnerByFamily = PartnerAccount::query()->get()->keyBy('productive_family_id');
        $rows = DB::table('order_settlements as s')
            ->join('orders as o', 'o.id', '=', 's.order_id')
            ->leftJoin('partner_order_terms as t', 't.order_id', '=', 's.order_id')
            ->whereNull('t.id')
            ->whereIn('s.productive_family_id', $partnerByFamily->keys()->all() ?: [0])
            ->orderBy('s.id')
            ->get(['s.order_id', 'o.number', 'o.created_at', 's.productive_family_id', 's.family_gross', 's.family_commission',
                's.family_net', 's.status', 's.family_wallet_transaction_id'])
            ->map(function ($r) use ($partnerByFamily, $partners) {
                $partner = $partnerByFamily[$r->productive_family_id];
                $gross = (float) $r->family_gross;
                $applied = (float) $r->family_commission;
                $today = (float) ($partners->zadCommissionRate($partner) ?? 0);
                $correct = round($gross * $today / 100, 2);

                return [
                    'order_id' => (int) $r->order_id, 'order_number' => $r->number, 'partner' => $partner->legal_name,
                    'partner_account_id' => $partner->id, 'order_date' => (string) $r->created_at, 'order_value' => $gross,
                    'rate_applied' => $gross > 0 ? round($applied / $gross * 100, 2) : 0.0, 'commission_applied' => $applied,
                    'partner_rate_today' => $today, 'commission_if_today_rate' => $correct,
                    'difference_if_today_rate' => round($applied - $correct, 2),
                    'settlement_status' => $r->status, 'wallet_credited' => $r->family_wallet_transaction_id !== null,
                    // The agreement in force on the order date is not stored anywhere: the owner must confirm it.
                    'needs_agreement_check' => true,
                    'proposed_action' => $applied > $correct
                        ? 'بعد اعتماد المالك ونسبة الاتفاق وقت الطلب: قيد تصحيحي لصالح الشريك بالفرق'
                        : ($applied < $correct ? 'بعد اعتماد المالك: قيد تصحيحي على الشريك بالفرق' : 'لا يلزم تصحيح'),
                ];
            })->values();

        $out = ['generated_at' => now()->toIso8601String(), 'applied' => false, 'orders' => $rows->all(),
            'total_difference_if_today_rate' => round($rows->sum('difference_if_today_rate'), 2)];
        if ($this->option('json')) {
            $this->line(json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        } else {
            $this->table(['order', 'partner', 'date', 'value', 'rate used', 'commission', 'rate today', 'diff', 'status'],
                $rows->map(fn ($r) => [$r['order_number'], $r['partner'], $r['order_date'], $r['order_value'], $r['rate_applied'].'%',
                    $r['commission_applied'], $r['partner_rate_today'].'%', $r['difference_if_today_rate'], $r['settlement_status']])->all());
            $this->info('Dry run only: nothing was changed.');
        }

        return self::SUCCESS;
    }
}
