<?php

namespace App\Services\Partners;

use App\Models\PartnerFamilyProduct;
use App\Models\PartnerSupplyItem;
use Illuminate\Support\Carbon;

/**
 * The one answer to «how many can be sold now», for the cashier and the online store alike.
 *
 * sellable = stock − reserved (held by unpaid online orders) − expired units still on the shelf.
 * Batches are consumed first-expiring-first, so the units left on the shelf are the latest batches:
 * expired units on the shelf = max(0, stock − units of batches that have not expired).
 */
class PartnerStockService
{
    public function expiredOnShelf(PartnerFamilyProduct $p, ?Carbon $today = null): int
    {
        $today ??= now('Asia/Riyadh')->startOfDay();
        $batches = PartnerSupplyItem::query()->where('partner_family_product_id', $p->id)->where('qty_accepted', '>', 0)
            ->get(['qty_accepted', 'expires_on']);
        if ($batches->isEmpty() || $batches->whereNotNull('expires_on')->isEmpty()) {
            return 0;
        }
        // Returned, resellable units and stock entered without a batch are treated as not expiring.
        $notExpired = (int) $batches->filter(fn ($b) => $b->expires_on === null || ! Carbon::parse($b->expires_on)->lt($today))->sum('qty_accepted');
        $received = (int) $batches->sum('qty_accepted');
        $extra = max(0, (int) $p->stock - $received); // e.g. returns put back

        return max(0, (int) $p->stock - $notExpired - $extra);
    }

    public function sellable(PartnerFamilyProduct $p): int
    {
        return max(0, (int) $p->stock - (int) $p->reserved - $this->expiredOnShelf($p));
    }

    /** The nearest expiry among batches that still have units on the shelf (FEFO), for display. */
    public function nearestExpiry(PartnerFamilyProduct $p): ?string
    {
        return PartnerSupplyItem::query()->where('partner_family_product_id', $p->id)->where('qty_accepted', '>', 0)
            ->whereNotNull('expires_on')->whereDate('expires_on', '>=', now('Asia/Riyadh')->toDateString())
            ->orderBy('expires_on')->first(['expires_on'])?->expires_on?->toDateString();
    }
}
