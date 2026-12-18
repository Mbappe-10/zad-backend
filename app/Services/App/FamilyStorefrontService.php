<?php

namespace App\Services\App;

use App\Models\FamilyStoreGrant;
use App\Models\FamilyStorePlan;
use App\Models\ProductiveFamily;
use App\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class FamilyStorefrontService
{
    public const RANKS = ['free' => 0, 'silver' => 1, 'gold' => 2];

    public static function rank(?string $plan): int
    {
        return self::RANKS[$plan ?? 'free'] ?? 0;
    }

    /** The highest plan active right now wins; a queued lower plan never hides a higher one. */
    public function currentGrant(int $familyId): ?FamilyStoreGrant
    {
        return FamilyStoreGrant::query()
            ->where('productive_family_id', $familyId)
            ->whereNull('revoked_at')
            ->where('starts_at', '<=', now())
            ->where('ends_at', '>', now())
            ->get()
            ->sortByDesc(fn (FamilyStoreGrant $grant): string => self::rank($grant->plan_code).'|'.$grant->ends_at->format('U'))
            ->first();
    }

    /** Renewals and downgrades wait for every equal-or-higher plan; upgrades start now. */
    public function nextStart(int $familyId, string $planCode): Carbon
    {
        $rank = self::rank($planCode);
        $end = FamilyStoreGrant::query()
            ->where('productive_family_id', $familyId)
            ->whereNull('revoked_at')
            ->where('ends_at', '>', now())
            ->get()
            ->filter(fn (FamilyStoreGrant $grant): bool => self::rank($grant->plan_code) >= $rank)
            ->max('ends_at');

        return $end instanceof Carbon && $end->isFuture() ? $end->copy() : now();
    }

    /**
     * Activates a paid plan. Buying a higher plan applies immediately; the unused
     * paid time of lower plans is converted at the plans' price-per-day ratio and
     * added to the new plan, so nothing the family paid for is lost.
     */
    public function activatePurchase(int $familyId, string $planCode, int $durationDays, string $reason): FamilyStoreGrant
    {
        $rank = self::rank($planCode);
        $creditSeconds = 0;
        $target = FamilyStorePlan::query()->where('code', $planCode)->first();
        $targetRate = $this->pricePerSecond($target);

        $lower = FamilyStoreGrant::query()
            ->where('productive_family_id', $familyId)
            ->where('source', 'purchase')
            ->whereNull('revoked_at')
            ->where('ends_at', '>', now())
            ->lockForUpdate()
            ->get()
            ->filter(fn (FamilyStoreGrant $grant): bool => self::rank($grant->plan_code) < $rank);

        foreach ($lower as $grant) {
            $from = $grant->starts_at->isFuture() ? $grant->starts_at : now();
            $remaining = max(0, $grant->ends_at->timestamp - $from->timestamp);
            $rate = $this->pricePerSecond(FamilyStorePlan::query()->where('code', $grant->plan_code)->first());
            if ($remaining > 0 && $rate > 0 && $targetRate > 0) {
                $creditSeconds += (int) floor($remaining * $rate / $targetRate);
            }
            if ($grant->starts_at->isFuture()) {
                $grant->update(['revoked_at' => now(), 'revoked_by_role' => 'system',
                    'revocation_reason' => 'converted into '.$planCode.' upgrade']);
            } else {
                $grant->update(['ends_at' => now(), 'revoked_by_role' => 'system',
                    'revocation_reason' => 'upgraded to '.$planCode]);
            }
        }

        $start = $this->nextStart($familyId, $planCode);

        return FamilyStoreGrant::query()->create([
            'productive_family_id' => $familyId,
            'plan_code' => $planCode,
            'source' => 'purchase',
            'starts_at' => $start,
            'ends_at' => $start->copy()->addDays($durationDays)->addSeconds($creditSeconds),
            'reason' => $reason.($creditSeconds > 0 ? ' (+'.round($creditSeconds / 86400, 1).' days upgrade credit)' : ''),
        ]);
    }

    /** Ends every active and queued plan of the family. Refunds happen in Moyasar, not here. */
    public function cancelAll(int $familyId, string $role, ?int $userId, string $reason): int
    {
        $grants = FamilyStoreGrant::query()
            ->where('productive_family_id', $familyId)
            ->whereNull('revoked_at')
            ->where('ends_at', '>', now())
            ->lockForUpdate()
            ->get();
        foreach ($grants as $grant) {
            $grant->update(['revoked_at' => now(), 'revoked_by' => $userId,
                'revoked_by_role' => $role, 'revocation_reason' => $reason]);
        }

        return $grants->count();
    }

    /**
     * How many products the family's current plan allows. 0 means unlimited.
     * Falls back to the platform-wide limit when a plan does not define one.
     */
    public function productLimit(Store $store, int $platformLimit): int
    {
        $capabilities = $this->catalogEntitlement($store->productiveFamily)['capabilities'] ?? [];
        if (array_key_exists('max_products', $capabilities) && is_numeric($capabilities['max_products'])) {
            return max(0, (int) $capabilities['max_products']);
        }

        return max(1, $platformLimit);
    }

        private function pricePerSecond(?FamilyStorePlan $plan): float
    {
        if (! $plan || (int) $plan->duration_days < 1) {
            return 0.0;
        }

        return (float) $plan->price / ((int) $plan->duration_days * 86400);
    }

    public function entitlement(?ProductiveFamily $family): array
    {
        // The home feed asks for the same store's plan once per product, which
        // was 2–3 queries each time. A read-only web request can't change a
        // plan, so it reuses the first answer. Writes and console jobs (no route) don't.
        $request = request();
        $memo = $request->route() !== null && $request->isMethodSafe();
        $attributes = $request->attributes;
        $memoKey = 'zad.catalog.entitlement.'.($family?->id ?? 0);
        if ($memo && $attributes->has($memoKey)) {
            return $attributes->get($memoKey);
        }

        $grant = $family ? $this->currentGrant($family->id) : null;
        $plan = $this->planByCode($grant?->plan_code ?? 'free');
        $plan ??= $this->planByCode('free');

        $result = $this->entitlementPayload($grant, $plan);
        if ($memo) {
            $attributes->set($memoKey, $result);
        }

        return $result;
    }

    private function planByCode(string $code): ?FamilyStorePlan
    {
        $request = request();
        if ($request->route() === null || ! $request->isMethodSafe()) {
            return FamilyStorePlan::query()->where('code', $code)->first();
        }
        $key = 'zad.catalog.plan.'.$code;
        if (! $request->attributes->has($key)) {
            $request->attributes->set($key, FamilyStorePlan::query()->where('code', $code)->first());
        }

        return $request->attributes->get($key);
    }

    private function entitlementPayload(mixed $grant, ?FamilyStorePlan $plan): array
    {
        return [
            'plan' => $plan?->code ?? 'free',
            'capabilities' => $plan?->capabilities ?? [],
            'source' => $grant?->source ?? 'free',
            'grant_id' => $grant?->id,
            'starts_at' => $grant?->starts_at?->toISOString(),
            'ends_at' => $grant?->ends_at?->toISOString(),
        ];
    }

    // Cache schema availability for this HTTP request only. A worker can serve
    // the catalog before the subscriptions migration has finished.
    public function catalogPlansReady(): bool
    {
        $attributes = request()->attributes;
        $key = 'zad.catalog.family_plan_schema';
        if (! $attributes->has($key)) {
            $attributes->set($key, Schema::hasTable('family_store_grants') && Schema::hasTable('family_store_plans'));
        }

        return $attributes->get($key);
    }

    public function catalogEntitlement(?ProductiveFamily $family): array
    {
        if (! $this->catalogPlansReady()) {
            return ['plan' => 'free', 'capabilities' => []];
        }

        return $this->entitlement($family);
    }

    /**
     * The storefront look a customer sees. A saved value always wins; a plan's own default fills
     * only what was never saved, so the live store matches the preview the family chose from.
     * Capabilities still gate what a plan may show.
     */
    public function design(Store $store, array $entitlement): array
    {
        $stored = is_array($store->storefront_design) ? $store->storefront_design : [];
        $abilities = $entitlement['capabilities'];
        $defaults = self::PLAN_DESIGN[$entitlement['plan'] ?? 'free'] ?? self::PLAN_DESIGN['free'];

        $theme = ! empty($abilities['themes']) ? ($stored['theme'] ?? $defaults['theme']) : 'default';
        $font = ! empty($abilities['fonts']) ? ($stored['font'] ?? $defaults['font']) : 'system';
        $card = ! empty($abilities['product_cards']) ? ($stored['product_card'] ?? $defaults['product_card']) : 'standard';
        $accent = ! empty($abilities['themes'])
            ? ($stored['accent_color'] ?? self::THEME_ACCENT[$theme] ?? self::THEME_ACCENT['default'])
            : self::THEME_ACCENT['default'];

        // A saved shape and color replace the theme's look; both are checked against the approved catalog.
        $shape = ! empty($abilities['themes']) && \App\Support\StorefrontShapes::isShape($stored['shape'] ?? null) ? $stored['shape'] : null;
        $palette = ! empty($abilities['themes']) && \App\Support\StorefrontShapes::isColor($stored['color'] ?? null)
            ? \App\Support\StorefrontShapes::COLORS[$stored['color']]
            : null;

        return [
            'banner_url' => ! empty($abilities['banner']) ? $this->url($store->cover_path) : null,
            'theme' => $theme,
            'accent_color' => $palette['accent'] ?? $accent,
            'font' => $font,
            'product_card' => $card,
            'shape' => $shape,
            'color' => $palette === null ? null : ['id' => $stored['color'], 'bg' => $palette['bg'], 'surf' => $palette['surf'], 'ink' => $palette['ink'], 'mut' => $palette['mut'], 'accent' => $palette['accent'], 'accent2' => $palette['accent2'], 'line' => $palette['line']],
        ];
    }

    /** Plan defaults used only for fields the family never saved. Mirrors the family's preview. */
    private const PLAN_DESIGN = [
        'gold' => ['theme' => 'warm', 'font' => 'zad', 'product_card' => 'editorial'],
        'silver' => ['theme' => 'modern', 'font' => 'zad', 'product_card' => 'standard'],
        'free' => ['theme' => 'default', 'font' => 'system', 'product_card' => 'standard'],
    ];

    private const THEME_ACCENT = [
        'warm' => '#C2410C',
        'modern' => '#2563EB',
        'minimal' => '#334155',
        'default' => '#F97316',
    ];

    public function publicStore(Store $store): array
    {
        $entitlement = $this->catalogEntitlement($store->productiveFamily);

        return [
            'id' => $store->id,
            'name_ar' => $store->name_ar,
            'description_ar' => $store->description_ar,
            'logo_url' => $this->url($store->logo_path),
            'rating' => (float) $store->rating,
            'rating_count' => (int) $store->rating_count,
            'working_hours' => $store->working_hours ?? [],
            'is_open' => (bool) $store->is_open,
            'plan' => $entitlement['plan'],
            'design' => $this->design($store, $entitlement),
            // «اطلب على كيفك» button on the store page.
            'custom_orders_enabled' => $this->customOrdersEnabled($store),
        ];
    }

    private function customOrdersEnabled(Store $store): bool
    {
        try {
            return self::customOrdersOn()
                && (bool) app(CustomRequestService::class)->storeSettings($store)['enabled']
                && $store->pickup_latitude !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    /** One lookup per request, however many stores the page lists. */
    private static function customOrdersOn(): bool
    {
        return once(fn (): bool => \Illuminate\Support\Facades\Schema::hasColumn('stores', 'custom_orders')
            && (bool) app(CustomRequestService::class)->settings()['enabled']);
    }

    private function url(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        return Str::startsWith($path, ['https://', 'http://']) ? $path : Storage::disk('public')->url($path);
    }
}
