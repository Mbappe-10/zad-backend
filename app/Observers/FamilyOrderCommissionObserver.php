<?php

namespace App\Observers;

use App\Models\FamilyStorePlan;
use App\Models\Order;
use App\Models\PartnerAccount;
use App\Models\Store;
use App\Services\App\FamilyStorefrontService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Freezes the family-plan commission on each direct family's order when it is placed.
 * Later plan changes or commission edits never alter an order that already exists.
 * Partner stores are skipped: they use the partner's frozen ZAD Sync rate instead.
 */
class FamilyOrderCommissionObserver
{
    public function created(Order $order): void
    {
        if (! $order->store_id || ! Schema::hasColumn('orders', 'family_commission_percent')) {
            return;
        }
        $familyId = Store::query()->whereKey($order->store_id)->value('productive_family_id');
        if (! $familyId) {
            return;
        }
        $isPartnerStore = PartnerAccount::query()->where('productive_family_id', $familyId)->exists();
        if ($isPartnerStore) {
            return;
        }

        $planCode = app(FamilyStorefrontService::class)->currentGrant((int) $familyId)?->plan_code ?? 'free';
        $pct = FamilyStorePlan::query()->where('code', $planCode)->value('commission_percent');

        // Null means "no plan rate set": the settlement falls back to the global setting, never to a guess.
        DB::table('orders')->where('id', $order->id)->update(['family_commission_percent' => $pct]);
    }
}
