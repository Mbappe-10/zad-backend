<?php

namespace App\Services\App;

use App\Models\FamilyCashierGrant;
use App\Models\FamilyStorePlan;
use App\Models\ProductiveFamily;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Cashier Zad entitlement. Basic comes with the gold store plan; Pro is its own
 * subscription for any plan. Every price, feature switch and launch offer is
 * read from the cashier_pro plan row that the owner edits from the dashboard.
 */
class CashierZadService
{
    public const PLAN_CODE = 'cashier_pro';

    public const FEATURES = [
        'quick_sale' => 'البيع السريع والإيصال',
        'daily_stock' => 'طبخة اليوم والكميات',
        'inventory' => 'المخزون وظهور الكمية في المتجر',
        'materials' => 'المواد الخام والتغليف',
        'recipes' => 'وصفة المنتج والإنتاج والتكلفة',
        'day_close' => 'إقفال اليوم',
        'reports' => 'التقارير والتصدير',
        'batches' => 'دفعات الإنتاج',
        'batch_costing' => 'تكلفة الدفعة وربحها',
        'bulk_orders' => 'طلبات الكميات والعربون',
        'credit_book' => 'دفتر الآجل',
        'assistants' => 'الموظفين والصلاحيات والورديات',
        'menu_screens' => 'المنيو على الشاشات وإيصال الدفع عليها',
        'owner_dashboard' => 'لوحة المالك التفاعلية والمؤشرات',
        'receipt_style' => 'شكل الفاتورة: الفاتورة الطولية وشعار المتجر',
        'zatca' => 'الربط مع منصة فاتورة — المرحلة الثانية (اختياري)',
        'bazaar_mode' => 'وضع المعارض',
    ];

    private const DEFAULT_BASIC = ['quick_sale', 'daily_stock', 'day_close', 'reports'];

    /** Stock (quantities, materials, recipes, batches) belongs to Pro only; normal stores stay simple. */
    public const PRO_ONLY = ['inventory', 'materials', 'recipes', 'batches', 'batch_costing', 'owner_dashboard', 'receipt_style', 'zatca'];

    /**
     * Other subscriptions beside the monthly one (which is the plan row itself). The owner edits
     * their price and turns each on or off from the dashboard; the length never changes.
     * The year stays off until the owner turns it on.
     */
    public const EXTRA_PERIODS = [
        'year' => ['label' => 'سنة', 'days' => 365, 'price' => '720.00', 'enabled' => false],
        'week' => ['label' => 'أسبوع', 'days' => 7, 'price' => '19.00'],
        'day' => ['label' => 'يوم', 'days' => 1, 'price' => '4.80'],
    ];

    public function __construct(private readonly FamilyStorefrontService $storefront) {}

    public function ready(): bool
    {
        return Schema::hasTable('family_cashier_grants');
    }

    public function plan(): ?FamilyStorePlan
    {
        return FamilyStorePlan::query()->where('code', self::PLAN_CODE)->first();
    }

    /** Dashboard settings with defaults for anything missing. */
    public function settings(?FamilyStorePlan $plan = null): array
    {
        $plan ??= $this->plan();
        $caps = is_array($plan?->capabilities) ? $plan->capabilities : [];
        $features = [];
        foreach (self::FEATURES as $key => $label) {
            $row = $caps['features'][$key] ?? [];
            $features[$key] = [
                'label' => $label,
                'basic' => ! in_array($key, self::PRO_ONLY, true) && (bool) ($row['basic'] ?? in_array($key, self::DEFAULT_BASIC, true)),
                'pro' => (bool) ($row['pro'] ?? true),
            ];
        }
        $offer = (array) ($caps['launch_offer'] ?? []);
        $periods = [];
        foreach (self::EXTRA_PERIODS as $key => $default) {
            $row = (array) ($caps['periods'][$key] ?? []);
            $periods[$key] = [
                'enabled' => (bool) ($row['enabled'] ?? $default['enabled'] ?? true),
                'price' => (string) ($row['price'] ?? $default['price']),
                'duration_days' => $default['days'],
            ];
        }

        return [
            'name' => $plan?->name ?? 'كاشير زاد برو',
            'description' => $plan?->description,
            'price' => (string) ($plan?->price ?? '19.00'),
            'duration_days' => (int) ($plan?->duration_days ?? 30),
            'periods' => $periods,
            'selling_enabled' => (bool) ($plan?->is_visible ?? false),
            'available_for' => array_values((array) ($caps['available_for'] ?? ['free', 'silver', 'gold'])),
            // How many cashier-only products a family with the cashier may add.
            'cashier_only_limit' => (int) ($caps['cashier_only_limit'] ?? 100),
            // Employees and screens (menu, kitchen, customer) a Pro store may add.
            'staff_limit' => (int) ($caps['staff_limit'] ?? 7),
            'screens_limit' => (int) ($caps['screens_limit'] ?? 6),
            // Store plans that include the basic cashier (owner's choice; gold by default).
            'basic_for' => array_values((array) ($caps['basic_for'] ?? ['gold'])),
            'features' => $features,
            // Free Pro trial every family gets once, the first time she opens the cashier.
            'trial_enabled' => (bool) ($caps['trial_enabled'] ?? true),
            'trial_days' => (int) ($caps['trial_days'] ?? 3),
            // Optional "was" price shown struck through next to the real price.
            // Packaging photos are deleted on a schedule after this many days.
            'media_retention_days' => (int) ($caps['media_retention_days'] ?? 30),
            'compare_at_price' => isset($caps['compare_at_price']) && $caps['compare_at_price'] !== null ? (string) $caps['compare_at_price'] : null,
            'launch_offer' => [
                'enabled' => (bool) ($offer['enabled'] ?? false),
                'plan' => (string) ($offer['plan'] ?? 'gold'),
                'days' => (int) ($offer['days'] ?? 90),
                'until' => $offer['until'] ?? null,
            ],
        ];
    }

    /** What a buyer may choose from right now, longest first: only the periods that are on. */
    public function offers(?array $settings = null): array
    {
        $settings ??= $this->settings();
        $offers = [[
            'key' => 'month',
            'label' => $settings['duration_days'] === 30 ? 'شهر' : $settings['duration_days'].' يوم',
            'price' => $settings['price'],
            'compare_at_price' => $settings['compare_at_price'],
            'duration_days' => $settings['duration_days'],
        ]];
        foreach ($settings['periods'] as $key => $row) {
            if ($row['enabled']) {
                $offers[] = ['key' => $key, 'label' => self::EXTRA_PERIODS[$key]['label'], 'price' => $row['price'],
                    'compare_at_price' => null, 'duration_days' => $row['duration_days']];
            }
        }
        usort($offers, fn (array $a, array $b): int => $b['duration_days'] <=> $a['duration_days']);

        return $offers;
    }

    /** Price and length of one period, or null when the owner does not sell it. */
    public function offer(string $period): ?array
    {
        return collect($this->offers())->firstWhere('key', $period);
    }

    public static function periodLabel(int $days): string
    {
        return match ($days) {
            1 => 'يوم واحد (24 ساعة)', 7 => 'أسبوع (7 أيام)', 365 => 'سنة (365 يوم)', default => $days.' يوم',
        };
    }

    public function activeProGrant(int $familyId): ?FamilyCashierGrant
    {
        if (! $this->ready()) {
            return null;
        }

        return FamilyCashierGrant::query()->where('productive_family_id', $familyId)->whereNull('revoked_at')
            ->where('starts_at', '<=', now())->where('ends_at', '>', now())->orderByDesc('ends_at')->first();
    }

    /** Tier and feature switches for a family right now. */
    public function entitlement(?ProductiveFamily $family): array
    {
        $settings = $this->settings();
        $storePlan = $family ? ($this->storefront->catalogEntitlement($family)['plan'] ?? 'free') : 'free';
        // The partner plan includes the cashier at Pro level while the partner subscription runs,
        // ahead of any trial or bought Pro time.
        $partnerEnds = $family ? $this->partnerCashierEndsAt($family) : null;
        $pro = $family && ! $partnerEnds ? $this->activeProGrant($family->id) : null;
        $tier = $pro || $partnerEnds ? 'pro' : (in_array($storePlan, $settings['basic_for'], true) ? 'basic' : 'none');
        $features = [];
        foreach ($settings['features'] as $key => $row) {
            $features[$key] = $tier !== 'none' && (bool) $row[$tier];
        }
        $lastEnd = $family && $this->ready() ? FamilyCashierGrant::query()->where('productive_family_id', $family->id)
            ->whereNull('revoked_at')->max('ends_at') : null;

        return [
            'tier' => $tier,
            'store_plan' => $storePlan,
            'source' => $pro?->source ?? ($partnerEnds ? 'partner' : ($tier === 'basic' ? $storePlan : null)),
            'pro_ends_at' => $lastEnd && $pro ? Carbon::parse($lastEnd)->toISOString() : $partnerEnds?->toISOString(),
            'features' => $features,
            'can_buy_pro' => ! $partnerEnds && $settings['selling_enabled'] && in_array($storePlan, $settings['available_for'], true),
            'price' => $settings['price'],
            'compare_at_price' => $settings['compare_at_price'],
            'trial' => $pro?->source === 'trial',
            'trial_days' => $settings['trial_days'],
            'duration_days' => $settings['duration_days'],
            // A partner's cashier comes with the partner plan, so there is nothing to choose.
            'periods' => $partnerEnds ? [] : $this->offers($settings),
            'launch_offer' => $family ? $this->launchOfferFor($family, $storePlan, $settings) : null,
        ];
    }

    /** End of the running partner subscription, or null when this family is not an active partner. */
    private function partnerCashierEndsAt(ProductiveFamily $family): ?Carbon
    {
        $partner = \App\Models\PartnerAccount::query()->where('productive_family_id', $family->id)
            ->first(['status', 'subscription_ends_at']);
        if (! $partner || $partner->status === 'suspended' || ! $partner->subscription_ends_at?->isFuture()) {
            return null;
        }

        return Carbon::parse($partner->subscription_ends_at);
    }

    public function launchOfferFor(ProductiveFamily $family, string $storePlan, ?array $settings = null): ?array
    {
        $offer = ($settings ?? $this->settings())['launch_offer'];
        if (! $offer['enabled'] || $offer['days'] < 1 || ! $this->ready()) {
            return null;
        }
        if ($offer['until'] && Carbon::parse($offer['until'])->endOfDay()->isPast()) {
            return null;
        }
        if ($offer['plan'] !== 'all' && $storePlan !== $offer['plan']) {
            return null;
        }
        $used = FamilyCashierGrant::query()->where('productive_family_id', $family->id)->where('source', 'launch_offer')->exists();

        return $used ? null : ['days' => $offer['days'], 'until' => $offer['until']];
    }

    /** Pro time is added after any Pro time the family already has. */
    /** Gives the free trial once per family (never again, even after it ends). */
    public function startTrialIfEligible(ProductiveFamily $family): ?FamilyCashierGrant
    {
        $settings = $this->settings();
        if (! $this->ready() || ! $settings['trial_enabled'] || $settings['trial_days'] < 1) {
            return null;
        }
        // Partners never get the trial: the cashier comes with their partner plan.
        if (\App\Models\PartnerAccount::query()->where('productive_family_id', $family->id)->exists()) {
            return null;
        }

        return \Illuminate\Support\Facades\DB::transaction(function () use ($family, $settings): ?FamilyCashierGrant {
            ProductiveFamily::query()->whereKey($family->id)->lockForUpdate()->first();
            if (FamilyCashierGrant::query()->where('productive_family_id', $family->id)->exists()) {
                return null;
            }

            return $this->addTime($family->id, $settings['trial_days'] * 86400, 'trial', 'تجربة مجانية');
        });
    }

    public function addTime(int $familyId, int $seconds, string $source, ?string $reason = null, ?int $purchaseId = null, ?int $by = null): FamilyCashierGrant
    {
        abort_unless($seconds >= 3600 && $seconds <= 3650 * 86400, 422, 'المدة غير صحيحة.');
        $last = FamilyCashierGrant::query()->where('productive_family_id', $familyId)->whereNull('revoked_at')
            ->where('ends_at', '>', now())->max('ends_at');
        $start = $last ? Carbon::parse($last) : now();

        return FamilyCashierGrant::query()->create([
            'productive_family_id' => $familyId,
            'plan_code' => 'pro',
            'source' => $source,
            'starts_at' => $start,
            'ends_at' => $start->copy()->addSeconds($seconds),
            'purchase_id' => $purchaseId,
            'created_by' => $by,
            'reason' => $reason,
        ]);
    }
}
