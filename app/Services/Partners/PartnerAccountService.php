<?php

namespace App\Services\Partners;

use App\Models\AppProfile;
use App\Models\FamilyStorePlan;
use App\Models\FamilyStorePurchase;
use App\Models\PartnerAccount;
use App\Models\ProductiveFamily;
use App\Models\RolePortalRecord;
use App\Models\Store;
use App\Models\User;
use App\Services\App\CashierAccountService;
use App\Services\App\CashierStaffService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * «حساب شريك»: a shop that sells families' products on consignment under its own brand.
 *
 * The partner is an ordinary family account (so the cashier, staff and store code are reused)
 * plus one `partner_accounts` row. Its store is an ordinary market store: it starts `pending`, the admin
 * approves it from the stores page like any family store, and its products appear in the Zad market.
 */
class PartnerAccountService
{
    public const PLAN_CODE = 'partner';

    public const STORE_STATUS = 'pending';

    public function __construct(private readonly CashierStaffService $staff) {}

    public function plan(): ?FamilyStorePlan
    {
        return FamilyStorePlan::query()->where('code', self::PLAN_CODE)->first();
    }

    public function forFamily(?ProductiveFamily $family): ?PartnerAccount
    {
        return $family ? PartnerAccount::query()->where('productive_family_id', $family->id)->first() : null;
    }

    public function forUser(?User $user): ?PartnerAccount
    {
        $familyId = $user ? AppProfile::query()->where('user_id', $user->id)->value('productive_family_id') : null;

        return $familyId ? PartnerAccount::query()->where('productive_family_id', $familyId)->first() : null;
    }

    /** The admin-set rate, or the plan default. Never set or read from the partner's request. */
    public function zadCommissionRate(PartnerAccount $partner): ?float
    {
        if ($partner->zad_commission_rate !== null) {
            return (float) $partner->zad_commission_rate;
        }
        $default = data_get($this->plan()?->capabilities, 'default_zad_commission_rate');

        return is_numeric($default) ? (float) $default : null;
    }

    /**
     * Completes a partner after Google sign-in: the Google user becomes the partner owner.
     * The 4-digit PIN is the cashier owner PIN only (shop devices), never the account login.
     *
     * @return array{0: User, 1: AppProfile, 2: Store, 3: PartnerAccount}
     */
    public function register(array $data, User $user): array
    {
        $phone = CashierAccountService::normalizePhone($data['phone']);
        $email = Str::lower(trim((string) $user->email));
        abort_if($this->forUser($user) !== null, 409, 'عندك حساب شريك. افتح لوحة الشريك.');
        $profile = AppProfile::query()->where('user_id', $user->id)->first();
        abort_if($profile?->productive_family_id !== null || $profile?->driver_id !== null, 409,
            'هذا الإيميل مسجّل بحساب ثاني في زاد سينك. سجّل الشريك بإيميل جوجل ثاني.');
        if (ProductiveFamily::withTrashed()->where('phone', $phone)->exists()) {
            throw ValidationException::withMessages(['phone' => ['هذا الجوال مسجّل بحساب ثاني. استخدم جوال المنشأة.']]);
        }
        if (ProductiveFamily::withTrashed()->where('email', $email)->exists()) {
            throw ValidationException::withMessages(['email' => ['هذا الإيميل مسجّل بحساب أسرة. سجّل الشريك بإيميل ثاني.']]);
        }

        return DB::transaction(function () use ($data, $phone, $email, $user, $profile): array {
            $owner = trim($data['owner_name']);
            $storeName = trim($data['store_name']);
            $user->forceFill(['phone' => $user->phone ?: $phone])->save();
            $family = ProductiveFamily::query()->create([
                'code' => 'PRT-'.Str::upper(Str::random(8)),
                'owner_name' => $owner, 'phone' => $phone, 'email' => $email,
                'status' => 'active', 'approved_at' => now(),
                'metadata' => ['account_type' => 'partner', 'store_name' => $storeName, 'subscription_plan' => 'free'],
            ]);
            $store = Store::query()->create([
                'productive_family_id' => $family->id,
                'name_ar' => $storeName,
                'slug' => (Str::slug(Str::limit(Str::ascii($storeName), 40, '')) ?: 'partner').'-'.Str::lower(Str::random(8)),
                'status' => self::STORE_STATUS,
                'is_open' => false, 'rating' => 0, 'rating_count' => 0, 'working_hours' => [],
            ]);
            $profile ??= new AppProfile(['user_id' => $user->id]);
            $profile->forceFill([
                'user_id' => $user->id, 'productive_family_id' => $family->id,
                'roles' => array_values(array_unique([...((array) $profile->roles), 'productive_family'])),
                'active_mode' => 'productive_family',
            ])->save();
            $store->setRelation('productiveFamily', $family);
            // Like any store on ZAD Sync: the wallet exists from the start (balance zero).
            \App\Models\Wallet::query()->firstOrCreate(
                ['owner_type' => ProductiveFamily::class, 'owner_id' => $family->id, 'currency' => 'SAR'],
                ['available_balance' => 0, 'pending_balance' => 0, 'is_frozen' => false],
            );
            $this->staff->ownerRow($store)->forceFill(['name' => $owner, 'pin_hash' => Hash::make($data['pin'])])->save();
            $partner = PartnerAccount::query()->create([
                'productive_family_id' => $family->id,
                'legal_name' => trim($data['legal_name']),
                'unified_number' => $data['unified_number'] ?? null,
                'signatory_name' => $owner,
                'status' => 'pending_contract',
            ]);

            return [$user, $profile, $store, $partner];
        });
    }

    public function publishedContract(): ?RolePortalRecord
    {
        return RolePortalRecord::query()->where('role', 'partner')->where('module', 'contract')
            ->where('status', 'published')
            ->where(fn ($q) => $q->whereNull('effective_at')->orWhere('effective_at', '<=', now()))
            ->orderByDesc('version')->orderByDesc('id')->first();
    }

    /** True only when the partner signed the currently published version. */
    public function contractSigned(PartnerAccount $partner): bool
    {
        $contract = $this->publishedContract();

        return $contract !== null && RolePortalRecord::query()->where('role', 'partner')
            ->where('module', 'contract-acceptance')->where('owner_type', PartnerAccount::class)
            ->where('owner_id', $partner->id)->where('version', $contract->version)
            ->where('status', 'accepted')->exists();
    }

    /** Partners that never paid the partner plan count as new for «new partners only» coupons. */
    public function isNew(PartnerAccount $partner): bool
    {
        return $partner->first_paid_at === null && ! FamilyStorePurchase::query()
            ->where('productive_family_id', $partner->productive_family_id)
            ->where('plan_code', self::PLAN_CODE)->where('status', 'paid')->exists();
    }

    public function assertCanSubscribe(PartnerAccount $partner): void
    {
        abort_if($partner->status === 'suspended', 403, 'حساب الشريك موقوف. تواصل مع إدارة زاد سينك.');
        abort_unless($this->publishedContract() !== null, 409, 'عقد الشريك لم يُنشر بعد. تواصل مع إدارة زاد سينك.');
        abort_unless($this->contractSigned($partner), 409, 'وقّع عقد الشريك أولاً، وبعدها ادفع الاشتراك.');
    }

    /** Called inside the purchase transaction once a partner plan purchase is paid (or 100% coupon). */
    public function activateSubscription(FamilyStorePurchase $purchase): void
    {
        $partner = PartnerAccount::query()->where('productive_family_id', $purchase->productive_family_id)
            ->lockForUpdate()->firstOrFail();
        $from = $partner->subscription_ends_at && $partner->subscription_ends_at->isFuture()
            ? $partner->subscription_ends_at : now();
        $partner->update([
            'subscription_ends_at' => $from->copy()->addDays($purchase->duration_days),
            'first_paid_at' => $partner->first_paid_at ?? now(),
            'status' => $partner->status === 'suspended' ? 'suspended' : 'active',
        ]);
    }

    public function syncStatusAfterContract(PartnerAccount $partner): void
    {
        if ($partner->status === 'pending_contract' && $this->contractSigned($partner)) {
            $partner->update(['status' => $partner->subscription_ends_at?->isFuture() ? 'active' : 'pending_payment']);
        }
    }

    public function summary(PartnerAccount $partner): array
    {
        $family = $partner->family()->with('store')->first();

        return [
            'id' => $partner->id,
            'legal_name' => $partner->legal_name,
            'unified_number' => $partner->unified_number,
            'signatory_name' => $partner->signatory_name,
            'store_name' => $family?->store?->name_ar,
            'store_id' => $family?->store?->id,
            'status' => $partner->status,
            'contract_published' => $this->publishedContract() !== null,
            'contract_signed' => $this->contractSigned($partner),
            'subscription_ends_at' => $partner->subscription_ends_at?->toIso8601String(),
            'subscription_active' => (bool) $partner->subscription_ends_at?->isFuture(),
            'zad_commission_rate' => $this->zadCommissionRate($partner),
            'partner_commission_rate' => $partner->partner_commission_rate !== null ? (float) $partner->partner_commission_rate : null,
        ];
    }
}
