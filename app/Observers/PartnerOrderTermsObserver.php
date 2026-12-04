<?php

namespace App\Observers;

use App\Models\Order;
use App\Models\PartnerAccount;
use App\Models\PartnerOrderTerm;
use App\Services\Partners\PartnerAccountService;
use Illuminate\Support\Facades\Schema;

/**
 * Freezes a partner's ZAD Sync rate on every order placed in its store, inside the order's own transaction.
 * The partner is found from the order's store on the server (store → market family → partner account),
 * never from anything the customer sends. Orders of direct families are left alone.
 */
class PartnerOrderTermsObserver
{
    public function created(Order $order): void
    {
        if (! $order->store_id || ! Schema::hasTable('partner_order_terms')) {
            return;
        }
        $familyId = \App\Models\Store::query()->whereKey($order->store_id)->value('productive_family_id');
        $partner = $familyId ? PartnerAccount::query()->where('productive_family_id', $familyId)->first() : null;
        if ($partner === null) {
            return;
        }
        $rate = app(PartnerAccountService::class)->zadCommissionRate($partner);
        PartnerOrderTerm::query()->create([
            'order_id' => $order->id, 'partner_account_id' => $partner->id, 'store_id' => $order->store_id,
            // No rate configured at all: 0 is recorded and shown, never a guess.
            'zad_rate' => $rate ?? 0,
            'rate_source' => $partner->zad_commission_rate !== null ? 'partner' : ($rate !== null ? 'plan' : 'missing'),
            'basis' => PartnerOrderTerm::BASIS, 'channel' => 'zad_market',
        ]);
    }
}
