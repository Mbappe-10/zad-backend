<?php

namespace App\Services\App;

use App\Models\AppProfile;
use App\Models\CashierStaff;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * «كاشير فقط»: a shop that wants the cashier without a store in the market.
 *
 * The account is a family whose store has status `cashier_only`, so every
 * market query (which only lists `active` stores) never shows it. The owner
 * signs in with the phone number and the 4-digit cashier PIN; the PIN is only
 * kept hashed, so support resets it instead of reading it.
 */
class CashierAccountService
{
    public const STORE_STATUS = 'cashier_only';

    private const MAX_FAILS = 5;

    private const LOCK_MINUTES = 15;

    public function __construct(
        private readonly CashierStaffService $staff,
        private readonly CashierZadService $cashier,
    ) {}

    public static function normalizePhone(string $phone): string
    {
        $phone = preg_replace('/[^0-9+]/', '', trim($phone)) ?? '';
        if (str_starts_with($phone, '+966')) {
            $phone = '0'.substr($phone, 4);
        } elseif (str_starts_with($phone, '00966')) {
            $phone = '0'.substr($phone, 5);
        } elseif (str_starts_with($phone, '966')) {
            $phone = '0'.substr($phone, 3);
        } elseif (str_starts_with($phone, '5') && strlen($phone) === 9) {
            $phone = '0'.$phone;
        }

        return $phone;
    }

    public static function isCashierOnly(?Store $store): bool
    {
        return $store?->status === self::STORE_STATUS;
    }

    /** @return array{0: User, 1: AppProfile, 2: Store} */
    public function register(array $data): array
    {
        $phone = self::normalizePhone($data['phone']);
        $email = Str::lower(trim($data['email']));
        if (ProductiveFamily::withTrashed()->where('phone', $phone)->exists()) {
            throw ValidationException::withMessages(['phone' => ['هذا الرقم مسجّل عندنا. ادخل بالجوال والرمز، ولو نسيت الرمز تواصل مع الدعم.']]);
        }
        if (User::withTrashed()->where('email', $email)->exists() || ProductiveFamily::withTrashed()->where('email', $email)->exists()) {
            throw ValidationException::withMessages(['email' => ['هذا الإيميل مسجّل بحساب ثاني. استخدم إيميل ثاني أو تواصل مع الدعم.']]);
        }

        return DB::transaction(function () use ($data, $phone, $email): array {
            $owner = trim($data['owner_name']);
            $storeName = trim($data['store_name']);
            $user = User::query()->create([
                'name' => $owner,
                'email' => $email,
                'phone' => $phone,
                'password' => Hash::make(Str::random(40)),
                'auth_provider' => 'cashier_pin',
            ]);
            $family = ProductiveFamily::query()->create([
                'code' => 'CSH-'.Str::upper(Str::random(8)),
                'owner_name' => $owner,
                'phone' => $phone,
                'email' => $email,
                'status' => 'active',
                'approved_at' => now(),
                'metadata' => ['account_type' => 'cashier_only', 'store_name' => $storeName, 'subscription_plan' => 'free'],
            ]);
            $store = Store::query()->create([
                'productive_family_id' => $family->id,
                'name_ar' => $storeName,
                'slug' => $this->slug($storeName, $family->id),
                'status' => self::STORE_STATUS,
                'is_open' => false,
                'rating' => 0,
                'rating_count' => 0,
                'working_hours' => [],
            ]);
            $profile = AppProfile::query()->create([
                'user_id' => $user->id,
                'productive_family_id' => $family->id,
                'roles' => ['productive_family'],
                'active_mode' => 'productive_family',
            ]);
            $store->setRelation('productiveFamily', $family);
            $this->staff->ownerRow($store)->forceFill(['name' => $owner, 'pin_hash' => Hash::make($data['pin'])])->save();
            // «اشتراك 30 يوم» goes straight to payment, so no trial is started for it.
            if (($data['start'] ?? 'trial') === 'trial') {
                $this->cashier->startTrialIfEligible($family);
            }

            return [$user, $profile, $store];
        });
    }

    /** @return array{0: User, 1: AppProfile, 2: Store} */
    /** $lockout false (partner login): wrong PINs are simply refused, never a wait or a countdown. */
    public function login(string $rawPhone, string $pin, bool $lockout = true): array
    {
        $phone = self::normalizePhone($rawPhone);
        $key = 'cashier-pin-login:'.sha1($phone);
        if ($lockout && (int) Cache::get($key, 0) >= self::MAX_FAILS) {
            abort(429, 'حاولت كثير. جرّب بعد '.self::LOCK_MINUTES.' دقيقة، ولو نسيت الرمز تواصل مع الدعم.');
        }
        $fail = function () use ($key, $lockout): never {
            if (! $lockout) {
                throw ValidationException::withMessages(['pin' => ['الجوال أو الرمز غلط.']]);
            }
            $count = (int) Cache::get($key, 0) + 1;
            Cache::put($key, $count, now()->addMinutes(self::LOCK_MINUTES));
            $left = self::MAX_FAILS - $count;
            throw ValidationException::withMessages(['pin' => [$left > 0
                ? "الجوال أو الرمز غلط. باقي لك {$left} محاولات."
                : 'الجوال أو الرمز غلط. انقفل الدخول '.self::LOCK_MINUTES.' دقيقة.']]);
        };

        $family = ProductiveFamily::query()->where('phone', $phone)->first();
        $store = $family ? Store::query()->with('productiveFamily')->where('productive_family_id', $family->id)->first() : null;
        $owner = $store ? CashierStaff::query()->where('store_id', $store->id)->where('role', 'owner')->first() : null;
        if (! $owner?->pin_hash || ! Hash::check($pin, $owner->pin_hash)) {
            $fail();
        }
        $profile = AppProfile::query()->where('productive_family_id', $family->id)->orderBy('id')->get()
            ->first(fn (AppProfile $p) => in_array('productive_family', (array) $p->roles, true));
        $user = $profile ? User::query()->find($profile->user_id) : null;
        abort_unless($user !== null, 403, 'الحساب ما له مستخدم مربوط. تواصل مع الدعم.');
        Cache::forget($key);
        if ($profile->active_mode !== 'productive_family') {
            $profile->forceFill(['active_mode' => 'productive_family'])->save();
        }
        $owner->forceFill(['last_seen_at' => now()])->saveQuietly();

        return [$user, $profile->fresh(), $store];
    }

    /** New random 4-digit PIN for a staff member (owner by default); returned once, stored hashed. */
    public function resetPin(Store $store, ?int $staffId): array
    {
        $staff = $staffId
            ? CashierStaff::query()->where('store_id', $store->id)->whereKey($staffId)->whereNull('removed_at')->firstOrFail()
            : $this->staff->ownerRow($store->loadMissing('productiveFamily'));
        $pin = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        $this->staff->update($staff, ['pin' => $pin]);
        Cache::forget('cashier-pin-login:'.sha1((string) $store->productiveFamily?->phone));

        return [$staff, $pin];
    }

    private function slug(string $name, int $familyId): string
    {
        $base = Str::slug($name) ?: 'cashier-'.$familyId;
        $slug = $base;
        for ($i = 1; Store::withTrashed()->where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }
}
