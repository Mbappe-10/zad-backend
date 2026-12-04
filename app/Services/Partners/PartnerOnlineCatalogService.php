<?php

namespace App\Services\Partners;

use App\Models\PartnerAccount;
use App\Models\PartnerFamily;
use App\Models\PartnerFamilyProduct;
use App\Models\PartnerSupplyItem;
use App\Models\Product;
use App\Models\Store;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * «متجري الإلكتروني»: the partner chooses which of its families' products appear in its online store.
 *
 * A published product gets one market `products` row in the partner's own store (its shop window): name,
 * price and picture under the partner's single brand, linked to the family product. That row never holds
 * quantity: availability always comes from PartnerStockService on the family product. Hiding a product only
 * hides the window; the stock, the cashier and the history are untouched. Nothing is ever deleted.
 */
class PartnerOnlineCatalogService
{
    public function __construct(
        private readonly PartnerStockService $stock,
        private readonly PartnerTradeService $trade,
    ) {}

    public function store(PartnerAccount $partner): Store
    {
        return Store::query()->where('productive_family_id', $partner->productive_family_id)->firstOrFail();
    }

    /** Why a product cannot be published now, or null when it can. */
    public function blocker(PartnerFamilyProduct $p): ?string
    {
        $family = PartnerFamily::query()->find($p->partner_family_id);
        if (! $p->is_active) {
            return 'المنتج موقوف.';
        }
        if ($family?->status !== 'active') {
            return 'الأسرة مو فعّالة.';
        }
        if ($this->trade->contractFor($family) === null) {
            return 'الأسرة ما وقّعت عقد الوكالة الحالي.';
        }
        if ($this->stock->sellable($p) < 1) {
            return $this->stock->expiredOnShelf($p) > 0 ? 'الكمية الموجودة منتهية الصلاحية.' : 'ما فيه كمية مستلمة متاحة للبيع.';
        }

        return null;
    }

    /** The partner's view: every family product with quantities, expiry, share and online state. */
    public function listing(PartnerAccount $partner, array $filters = []): array
    {
        $families = PartnerFamily::query()->where('partner_account_id', $partner->id)->pluck('store_name', 'id');
        $default = (float) ($partner->families_commission_rate ?? 20);
        $q = trim((string) ($filters['q'] ?? ''));

        return PartnerFamilyProduct::query()->where('partner_account_id', $partner->id)
            ->when($filters['family_id'] ?? null, fn ($w, $id) => $w->where('partner_family_id', $id))
            ->when($q !== '', fn ($w) => $w->where('name', 'like', '%'.$q.'%'))
            ->orderBy('name')->get()
            ->map(function (PartnerFamilyProduct $p) use ($families, $default) {
                $received = (int) PartnerSupplyItem::query()->where('partner_family_product_id', $p->id)->sum('qty_accepted');
                $blocker = $this->blocker($p);

                return [
                    'id' => $p->id, 'name' => $p->name, 'family_id' => $p->partner_family_id,
                    'family' => $families[$p->partner_family_id] ?? '—', 'price' => (float) $p->price,
                    'image' => $p->image ? url('/api/v1/app/partner-products/'.$p->id.'/image') : null,
                    'received' => $received, 'stock' => (int) $p->stock, 'reserved' => (int) $p->reserved,
                    'expired_on_shelf' => $this->stock->expiredOnShelf($p), 'sellable' => $this->stock->sellable($p),
                    'nearest_expiry' => $this->stock->nearestExpiry($p),
                    'commission_rate' => $p->commission_rate !== null ? (float) $p->commission_rate : $default,
                    'online_status' => $p->online_status, 'can_publish' => $blocker === null, 'blocker' => $blocker,
                ];
            })
            ->when(($filters['filter'] ?? null) === 'published', fn (Collection $c) => $c->where('online_status', 'published'))
            ->when(($filters['filter'] ?? null) === 'eligible', fn (Collection $c) => $c->where('can_publish', true))
            ->when(($filters['filter'] ?? null) === 'expiring', fn (Collection $c) => $c->filter(fn ($r) => $r['nearest_expiry'] !== null
                && $r['nearest_expiry'] <= now('Asia/Riyadh')->addDays(3)->toDateString()))
            ->when(($filters['filter'] ?? null) === 'out', fn (Collection $c) => $c->where('sellable', 0))
            ->values()->all();
    }

    /**
     * Publish or hide several products at once. Publishing refuses products that are not approved, not
     * available or expired, and says which and why; hiding always works.
     *
     * @return array{published: int[], hidden: int[], refused: array<int, string>}
     */
    public function setOnline(PartnerAccount $partner, array $ids, bool $publish, array $actor, ?string $ip = null): array
    {
        $products = PartnerFamilyProduct::query()->where('partner_account_id', $partner->id)->whereIn('id', $ids)->get();
        if ($products->count() !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['ids' => ['منتج غير موجود.']]);
        }
        $out = ['published' => [], 'hidden' => [], 'refused' => []];
        foreach ($products as $p) {
            if ($publish && ($why = $this->blocker($p)) !== null) {
                $out['refused'][$p->id] = $p->name.': '.$why;

                continue;
            }
            $p->forceFill(['online_status' => $publish ? 'published' : 'hidden', 'published_at' => $publish ? now() : $p->published_at])->save();
            $this->sync($p);
            $out[$publish ? 'published' : 'hidden'][] = $p->id;
        }
        if ($out['published'] || $out['hidden']) {
            app(PartnerFinanceAuditor::class)->log($partner->id, $publish ? 'online.published' : 'online.hidden', $actor,
                'partner_family_product', null, null, ['ids' => $publish ? $out['published'] : $out['hidden']], null, $ip);
        }

        return $out;
    }

    /** Every eligible product of the partner, in one go. */
    public function publishAllEligible(PartnerAccount $partner, array $actor, ?string $ip = null): array
    {
        $ids = PartnerFamilyProduct::query()->where('partner_account_id', $partner->id)->where('online_status', 'hidden')
            ->get()->filter(fn ($p) => $this->blocker($p) === null)->pluck('id')->all();

        return $ids ? $this->setOnline($partner, $ids, true, $actor, $ip) : ['published' => [], 'hidden' => [], 'refused' => []];
    }

    /**
     * Keeps the shop window in step with the family product: name, price, picture, and whether it can be
     * bought right now. Called after every change of stock, price, contract or online state.
     */
    public function sync(PartnerFamilyProduct $p): void
    {
        $window = Product::query()->withTrashed()->where('partner_family_product_id', $p->id)->first();
        if ($window === null && $p->online_status !== 'published') {
            return;
        }
        $partner = PartnerAccount::query()->find($p->partner_account_id);
        $store = $partner ? Store::query()->where('productive_family_id', $partner->productive_family_id)->first() : null;
        if ($store === null) {
            return;
        }
        $visible = $p->online_status === 'published';
        $window ??= new Product;
        $window->forceFill([
            'store_id' => $store->id, 'partner_family_product_id' => $p->id,
            'name_ar' => $p->name, 'description_ar' => $p->description ?? null, 'price' => $p->price,
            'images' => $p->image ? [url('/api/v1/app/partner-products/'.$p->id.'/image')] : [],
            'status' => $visible ? 'active' : 'draft',
            'is_available' => $visible && $this->blocker($p) === null,
        ]);
        if (Product::hasCashierColumns()) {
            // Quantity lives on the family product only; the market never counts this row's stock.
            $window->forceFill(['track_stock' => false, 'cashier_only' => false]);
        }
        if (\Illuminate\Support\Facades\Schema::hasColumn('products', 'preparation_mode')) {
            $window->forceFill(['preparation_mode' => Product::PREPARATION_READY_STOCK]);
        }
        $window->save();
    }
}
