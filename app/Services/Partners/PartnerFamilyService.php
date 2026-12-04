<?php

namespace App\Services\Partners;

use App\Models\PartnerAccount;
use App\Models\PartnerBranch;
use App\Models\PartnerFamily;
use App\Models\PartnerFamilyAudit;
use App\Models\PartnerFamilySession;
use App\Models\PartnerInvite;
use App\Services\App\CashierAccountService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The partner's own productive families: invite link, joining, approval and the family portal session.
 *
 * Every lookup is scoped to one partner; a family of another partner is never confirmed to exist.
 * National ID is stored encrypted (with consent) and only its last 4 digits are ever shown.
 */
class PartnerFamilyService
{
    public const SESSION_DAYS = 30;

    public function __construct(private readonly PartnerAccountService $partners) {}

    /* ---------------------------------------------------------------- invite link */

    /** The partner's active invite, created on first use. Returns [invite, plain token]. */
    public function invite(PartnerAccount $partner): array
    {
        $invite = PartnerInvite::query()->where('partner_account_id', $partner->id)
            ->where('status', 'active')->latest('id')->first();

        return $invite ? [$invite, $invite->token] : $this->newInvite($partner);
    }

    /** Old link stops working at once; families already joined are not affected. */
    public function rotateInvite(PartnerAccount $partner, ?string $ip): array
    {
        return DB::transaction(function () use ($partner, $ip): array {
            PartnerInvite::query()->where('partner_account_id', $partner->id)->where('status', 'active')
                ->update(['status' => 'revoked', 'revoked_at' => now()]);
            $this->audit($partner, null, 'partner', null, 'invite_rotated', null, null, $ip);

            return $this->newInvite($partner);
        });
    }

    private function newInvite(PartnerAccount $partner): array
    {
        $token = Str::random(32);
        $invite = PartnerInvite::query()->create([
            'partner_account_id' => $partner->id,
            'token_hash' => hash('sha256', $token),
            'token' => $token,
            'status' => 'active',
        ]);

        return [$invite, $token];
    }

    /** Public: only an active link of an active, paid partner opens the join page. */
    public function resolveInvite(string $token): PartnerInvite
    {
        $invite = PartnerInvite::query()->where('token_hash', hash('sha256', $token))->where('status', 'active')->first();
        $partner = $invite ? PartnerAccount::query()->find($invite->partner_account_id) : null;
        abort_unless($partner && $this->partnerOpen($partner), 404, 'رابط الدعوة غير صالح أو انتهى. اطلبي رابط جديد'.($partner ? ' من '.self::displayName($partner) : '').'.');

        return $invite;
    }

    public function partnerOpen(PartnerAccount $partner): bool
    {
        return $partner->status === 'active' && (bool) $partner->subscription_ends_at?->isFuture();
    }

    /** The name the family sees everywhere: the partner's own brand, never «الشريك». */
    public static function displayName(int|PartnerAccount|null $partner): string
    {
        $p = $partner instanceof PartnerAccount ? $partner : ($partner ? PartnerAccount::query()->find($partner) : null);

        return $p ? (string) (app(self::class)->brand($p)['name'] ?? $p->legal_name) : 'المتجر';
    }

    public function brand(PartnerAccount $partner): array
    {
        $store = $partner->family()->with('store')->first()?->store;

        return [
            'name' => $partner->brand_name ?: ($store?->name_ar ?: $partner->legal_name),
            'tagline' => $partner->brand_tagline,
            'color' => $partner->brand_color ?: '#F26A21',
            'logo' => $partner->brand_logo,
        ];
    }

    /* ---------------------------------------------------------------- joining */

    public function register(PartnerInvite $invite, array $data, ?string $ip): PartnerFamily
    {
        $phone = CashierAccountService::normalizePhone($data['phone']);
        $partnerId = $invite->partner_account_id;
        if (PartnerFamily::query()->where('partner_account_id', $partnerId)->where('phone', $phone)->exists()) {
            throw ValidationException::withMessages(['phone' => ['هذا الجوال مسجّل عند '.self::displayName($partnerId).'. ادخلي بالجوال والرمز.']]);
        }
        $branchId = $data['branch_id'] ?? null;
        if ($branchId !== null && ! PartnerBranch::query()->whereKey($branchId)
            ->where('partner_account_id', $partnerId)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['branch_id' => ['الفرع غير موجود.']]);
        }

        return DB::transaction(function () use ($invite, $data, $phone, $branchId, $ip): PartnerFamily {
            $family = PartnerFamily::query()->create([
                'partner_account_id' => $invite->partner_account_id,
                'partner_branch_id' => $branchId,
                'partner_invite_id' => $invite->id,
                'owner_name' => trim($data['owner_name']),
                'store_name' => trim($data['store_name']),
                'phone' => $phone,
                'national_id' => $data['national_id'],
                'national_id_last4' => substr($data['national_id'], -4),
                'fl_number' => $data['fl_number'] ?? null,
                'city' => $data['city'] ?? null,
                'status' => 'pending',
                'pin_hash' => Hash::make($data['pin']),
                'consent_at' => now(),
                'consent_ip' => $ip,
            ]);
            PartnerInvite::query()->whereKey($invite->id)->increment('joins_count');
            $partner = PartnerAccount::query()->findOrFail($invite->partner_account_id);
            $this->audit($partner, $family, 'family', $family->id, 'joined', null, null, $ip);

            return $family;
        });
    }

    /**
     * Phone + PIN. A wrong PIN is simply refused (no wait, by the owner's choice). When the same phone
     * is a family at more than one partner, the caller picks which one.
     *
     * @return PartnerFamily|array<int, array{id:int, partner:string}>
     */
    public function login(string $rawPhone, string $pin, ?int $familyId): PartnerFamily|array
    {
        $phone = CashierAccountService::normalizePhone($rawPhone);
        $matches = PartnerFamily::query()->where('phone', $phone)
            ->when($familyId, fn ($q) => $q->whereKey($familyId))->get()
            ->filter(fn (PartnerFamily $f) => Hash::check($pin, $f->pin_hash))->values();
        if ($matches->isEmpty()) {
            throw ValidationException::withMessages(['pin' => ['الجوال أو الرمز غلط.']]);
        }
        if ($matches->count() > 1) {
            return $matches->map(fn (PartnerFamily $f) => [
                'id' => $f->id, 'partner' => $this->brand($f->partner)['name'],
            ])->all();
        }

        return $matches->first();
    }

    /** Returns the plain token once; only its hash is stored. */
    public function openSession(PartnerFamily $family, ?string $ip, ?string $agent): string
    {
        $token = Str::random(64);
        PartnerFamilySession::query()->create([
            'partner_family_id' => $family->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addDays(self::SESSION_DAYS),
            'ip' => $ip,
            'user_agent' => Str::limit((string) $agent, 250, ''),
        ]);
        $family->forceFill(['last_login_at' => now()])->save();

        return $token;
    }

    public function familyForToken(?string $token): ?PartnerFamily
    {
        if (! $token || strlen($token) !== 64) {
            return null;
        }
        $session = PartnerFamilySession::query()->where('token_hash', hash('sha256', $token))
            ->whereNull('revoked_at')->where('expires_at', '>', now())->first();
        if (! $session) {
            return null;
        }
        if (! $session->last_used_at || $session->last_used_at->lt(now()->subMinutes(5))) {
            $session->forceFill(['last_used_at' => now()])->save();
        }

        return PartnerFamily::query()->find($session->partner_family_id);
    }

    public function revokeToken(string $token): void
    {
        PartnerFamilySession::query()->where('token_hash', hash('sha256', $token))->update(['revoked_at' => now()]);
    }

    public function revokeAll(PartnerFamily $family): void
    {
        PartnerFamilySession::query()->where('partner_family_id', $family->id)->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }

    /* ---------------------------------------------------------------- partner management */

    public function decide(PartnerAccount $partner, PartnerFamily $family, string $action, ?string $reason, int $actorId, ?string $ip): PartnerFamily
    {
        $allowed = [
            'approve' => ['pending', 'rejected'],
            'reject' => ['pending'],
            'suspend' => ['active'],
            'reactivate' => ['suspended'],
        ];
        abort_unless(in_array($family->status, $allowed[$action], true), 409, 'هذا الإجراء غير متاح على حالة الأسرة الحالية.');
        if (in_array($action, ['reject', 'suspend'], true) && blank($reason)) {
            throw ValidationException::withMessages(['reason' => ['اكتب السبب، يظهر للأسرة.']]);
        }
        $status = ['approve' => 'active', 'reject' => 'rejected', 'suspend' => 'suspended', 'reactivate' => 'active'][$action];
        $before = $family->status;
        $family->update([
            'status' => $status,
            'status_reason' => in_array($action, ['reject', 'suspend'], true) ? trim((string) $reason) : null,
            'approved_at' => $status === 'active' ? ($family->approved_at ?? now()) : $family->approved_at,
        ]);
        if ($status === 'suspended') {
            $this->revokeAll($family);
        }
        $this->audit($partner, $family, 'partner', $actorId, $action, ['status' => [$before, $status]], $reason, $ip);
        [$title, $body] = match ($action) {
            'approve', 'reactivate' => ['تم تفعيل حسابك عند '.self::displayName($partner), 'تقدرين الحين توردين منتجاتك، وتوقّعين عقد الوكالة.'],
            'reject' => [self::displayName($partner).' اعتذر عن الطلب', $reason],
            'suspend' => ['حسابك موقوف عند '.self::displayName($partner), $reason],
        };
        app(PartnerFamilyNotifier::class)->send($family, 'account_'.$action, $title, $body);

        return $family;
    }

    public function update(PartnerAccount $partner, PartnerFamily $family, array $data, int $actorId, ?string $ip): PartnerFamily
    {
        if (array_key_exists('partner_branch_id', $data) && $data['partner_branch_id'] !== null
            && ! PartnerBranch::query()->whereKey($data['partner_branch_id'])->where('partner_account_id', $partner->id)->exists()) {
            throw ValidationException::withMessages(['partner_branch_id' => ['الفرع غير موجود.']]);
        }
        $changes = [];
        foreach ($data as $key => $value) {
            $value = is_string($value) ? trim($value) : $value;
            if ($family->{$key} != $value) {
                $changes[$key] = [$family->{$key}, $value];
                $family->{$key} = $value;
            }
        }
        if ($changes) {
            $family->save();
            $this->audit($partner, $family, 'partner', $actorId, 'updated', $changes, null, $ip);
        }

        return $family;
    }

    /** New random PIN, shown to the partner once; every open session of the family is closed. */
    public function resetPin(PartnerAccount $partner, PartnerFamily $family, int $actorId, ?string $ip): string
    {
        $pin = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        $family->forceFill(['pin_hash' => Hash::make($pin)])->save();
        $this->revokeAll($family);
        $this->audit($partner, $family, 'partner', $actorId, 'pin_reset', null, null, $ip);

        return $pin;
    }

    public function audit(PartnerAccount $partner, ?PartnerFamily $family, string $actor, ?int $actorId, string $action, ?array $changes, ?string $reason, ?string $ip): void
    {
        PartnerFamilyAudit::query()->create([
            'partner_account_id' => $partner->id,
            'partner_family_id' => $family?->id,
            'actor' => $actor,
            'actor_id' => $actorId,
            'action' => $action,
            'changes' => $changes,
            'reason' => $reason,
            'ip' => $ip,
        ]);
    }

    public function payload(PartnerFamily $family, bool $forPartner = true): array
    {
        $branch = $family->partner_branch_id ? PartnerBranch::query()->find($family->partner_branch_id) : null;

        return [
            'id' => $family->id,
            'owner_name' => $family->owner_name,
            'store_name' => $family->store_name,
            'phone' => $family->phone,
            'national_id_masked' => '******'.$family->national_id_last4,
            'fl_number' => $family->fl_number,
            'vat_number' => $family->vat_number,
            'city' => $family->city,
            'branch' => $branch ? ['id' => $branch->id, 'name' => $branch->name] : null,
            'status' => $family->status,
            'status_reason' => $family->status_reason,
            'joined_at' => $family->created_at?->toIso8601String(),
            'approved_at' => $family->approved_at?->toIso8601String(),
        ] + ($forPartner ? ['last_login_at' => $family->last_login_at?->toIso8601String()] : []);
    }
}
