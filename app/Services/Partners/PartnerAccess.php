<?php

namespace App\Services\Partners;

use App\Models\PartnerAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Who may see a partner's finance, and how.
 *   owner      — the partner account itself: everything.
 *   accountant — reads finance; closes periods, records adjustments, imports statements, adds tax estimates, downloads archives.
 *   auditor    — financial reviewer: reads finance and downloads archives; changes nothing.
 * A member only ever reaches the one partner that added it; no other partner page (families, cashier, sales) opens to it.
 */
class PartnerAccess
{
    public const ROLES = ['accountant', 'auditor'];

    public function __construct(private readonly PartnerAccountService $partners) {}

    /** @return array{0: PartnerAccount, 1: string}|null */
    public function resolve(?User $user): ?array
    {
        if ($user === null) {
            return null;
        }
        if ($owner = $this->partners->forUser($user)) {
            return [$owner, 'owner'];
        }
        $m = DB::table('partner_members')->where('user_id', $user->id)->where('status', 'active')->latest('id')->first();
        $partner = $m ? PartnerAccount::query()->find($m->partner_account_id) : null;

        return $partner ? [$partner, $m->role] : null;
    }

    /** For a request: 403 unless the user's role is one of $roles. */
    public function require(?User $user, array $roles): array
    {
        $r = $this->resolve($user);
        abort_unless($r !== null, 403, 'هذه الصفحة لحسابات الشركاء فقط.');
        abort_if($r[0]->status === 'suspended', 403, 'حساب الشريك موقوف من إدارة زاد سينك.');
        abort_unless(in_array($r[1], $roles, true), 403, $r[1] === 'auditor'
            ? 'صلاحية المراجع المالي للاطلاع فقط.' : 'ما عندك صلاحية لهذا الإجراء.');

        return $r;
    }

    /** Called on a partner Google sign-in: an invited email gets linked to its user. */
    public function acceptFor(User $user): ?object
    {
        $m = DB::table('partner_members')->whereRaw('LOWER(email) = ?', [mb_strtolower((string) $user->email)])
            ->where('status', 'active')->latest('id')->first();
        if (! $m) {
            return null;
        }
        if ($m->user_id === null) {
            DB::table('partner_members')->where('id', $m->id)->update(['user_id' => $user->id, 'accepted_at' => now(), 'updated_at' => now()]);
        }

        return DB::table('partner_members')->find($m->id);
    }

    public function list(PartnerAccount $partner): array
    {
        return DB::table('partner_members')->where('partner_account_id', $partner->id)->latest('id')
            ->get(['id', 'email', 'role', 'status', 'accepted_at', 'revoked_at', 'added_by_name', 'created_at'])->all();
    }

    public function add(PartnerAccount $partner, string $email, string $role, string $actor): array
    {
        $email = mb_strtolower(trim($email));
        $fail = fn (string $m) => throw ValidationException::withMessages(['email' => [$m]]);
        if (! in_array($role, self::ROLES, true)) {
            throw ValidationException::withMessages(['role' => ['الصلاحية محاسب أو مراجع مالي.']]);
        }
        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        if ($user && ($this->partners->forUser($user) !== null)) {
            $fail('هذا الإيميل حساب شريك.');
        }
        if (DB::table('partner_members')->whereRaw('LOWER(email) = ?', [$email])->where('status', 'active')->exists()) {
            $fail('هذا الإيميل عضو نشط في حساب شريك.');
        }
        if (DB::table('partner_members')->where('partner_account_id', $partner->id)->where('status', 'active')->count() >= 10) {
            $fail('الحد 10 أعضاء.');
        }
        $id = DB::table('partner_members')->insertGetId(['partner_account_id' => $partner->id, 'email' => $email,
            'user_id' => $user?->id, 'role' => $role, 'status' => 'active', 'added_by_name' => $actor,
            'accepted_at' => null, 'created_at' => now(), 'updated_at' => now()]);
        app(PartnerFinanceAuditor::class)->log($partner->id, 'member.added', ['type' => 'partner', 'id' => null, 'name' => $actor],
            'member', $id, null, ['email' => $email, 'role' => $role]);

        return (array) DB::table('partner_members')->find($id);
    }

    public function revoke(PartnerAccount $partner, int $id, string $actor): void
    {
        $m = DB::table('partner_members')->where('partner_account_id', $partner->id)->where('id', $id)->first();
        abort_unless($m !== null, 404);
        DB::table('partner_members')->where('id', $id)->update(['status' => 'revoked', 'revoked_at' => now(), 'updated_at' => now()]);
        // Access is checked on every request, so a revoked member loses access at once.
        app(PartnerFinanceAuditor::class)->log($partner->id, 'member.revoked', ['type' => 'partner', 'id' => null, 'name' => $actor],
            'member', $id, ['email' => $m->email, 'role' => $m->role], null);
    }
}
