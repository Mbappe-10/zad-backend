<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\FamilyStorePlan;
use App\Models\FamilyStorePurchase;
use App\Models\PartnerAccount;
use App\Models\PartnerCouponAudit;
use App\Models\PartnerStoreCoupon;
use App\Models\PartnerStoreCouponUsage;
use App\Models\PartnerSubscriptionCoupon;
use App\Models\PartnerSubscriptionCouponRedemption;
use App\Models\PlatformAuditLog;
use App\Services\Partners\PartnerAccountService;
use App\Services\Partners\PartnerStoreCouponService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** «إدارة الشركاء» in the admin dashboard. Platform owner only. */
class PartnerAdminController extends Controller
{
    public function __construct(
        private readonly PartnerAccountService $partners,
        private readonly PartnerStoreCouponService $storeCoupons,
    ) {}

    private function owner(Request $request): void
    {
        abort_unless($request->user()?->isPlatformOwner(), 403, 'إدارة الشركاء خاصة بمالك المنصة.');
    }

    public function overview(Request $request): JsonResponse
    {
        $this->owner($request);
        $paid = FamilyStorePurchase::query()->where('plan_code', PartnerAccountService::PLAN_CODE)->where('status', 'paid');

        return response()->json(['data' => [
            'partners' => PartnerAccount::query()->select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status'),
            'subscriptions_paid' => (clone $paid)->count(),
            'subscriptions_revenue_halalas' => (int) (clone $paid)->sum('amount_halalas'),
            'store_coupons_pending' => PartnerStoreCoupon::query()->where('status', 'pending_review')->count(),
            'subscription_coupons_active' => PartnerSubscriptionCoupon::query()->where('status', 'active')->count(),
        ]]);
    }

    // ───────────── accounts ─────────────

    public function accounts(Request $request): JsonResponse
    {
        $this->owner($request);
        $search = trim((string) $request->query('search', ''));
        $rows = PartnerAccount::query()->with('family.store')
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('legal_name', 'like', "%{$search}%")
                ->orWhere('unified_number', 'like', "%{$search}%")))
            ->latest('id')->limit(200)->get();

        return response()->json(['data' => $rows->map(fn (PartnerAccount $p) => $this->partners->summary($p) + [
            'phone' => $p->family?->phone, 'email' => $p->family?->email, 'created_at' => $p->created_at?->toIso8601String(),
            'zad_commission_override' => $p->zad_commission_rate !== null ? (float) $p->zad_commission_rate : null,
            'suspended_reason' => $p->suspended_reason,
            // Counts only: by the partner contract, Zad does not see the partner's families themselves.
            'families_count' => \App\Models\PartnerFamily::query()->where('partner_account_id', $p->id)->where('status', 'active')->count(),
            'branches_count' => \App\Models\PartnerBranch::query()->where('partner_account_id', $p->id)->where('is_active', true)->count(),
        ])->values()]);
    }

    public function updateAccount(Request $request, PartnerAccount $partner): JsonResponse
    {
        $this->owner($request);
        $data = $request->validate([
            'zad_commission_rate' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:50'],
            'status' => ['sometimes', Rule::in(['active', 'suspended'])],
            'reason' => ['required_if:status,suspended', 'nullable', 'string', 'max:300'],
        ]);
        $before = $partner->only(['zad_commission_rate', 'status', 'suspended_reason']);
        $updates = [];
        if (array_key_exists('zad_commission_rate', $data)) {
            $updates['zad_commission_rate'] = $data['zad_commission_rate'] === null ? null : round((float) $data['zad_commission_rate'], 2);
        }
        if (($data['status'] ?? null) === 'suspended') {
            $updates += ['status' => 'suspended', 'suspended_reason' => $data['reason']];
        } elseif (($data['status'] ?? null) === 'active' && $partner->status === 'suspended') {
            $signed = $this->partners->contractSigned($partner);
            $updates += ['suspended_reason' => null, 'status' => ! $signed ? 'pending_contract'
                : ($partner->subscription_ends_at?->isFuture() ? 'active' : 'pending_payment')];
        }
        $partner->update($updates);
        PlatformAuditLog::query()->create([
            'user_id' => $request->user()->id, 'resource' => 'partner_accounts', 'record_id' => $partner->id,
            'action' => 'update', 'before' => $before, 'after' => $partner->only(array_keys($before)),
            'ip_address' => $request->ip(), 'user_agent' => substr((string) $request->userAgent(), 0, 500),
        ]);

        return response()->json(['data' => $this->partners->summary($partner->fresh())]);
    }

    // ───────────── full management of one partner ─────────────

    /** The partner owner's login user (the Google account). */
    private function partnerUser(PartnerAccount $partner): ?\App\Models\User
    {
        $profile = \App\Models\AppProfile::query()->where('productive_family_id', $partner->productive_family_id)
            ->orderBy('id')->get()->first(fn ($p) => in_array('productive_family', (array) $p->roles, true));

        return $profile ? \App\Models\User::query()->find($profile->user_id) : null;
    }

    private function log(Request $request, PartnerAccount $partner, string $action, array $before, array $after): void
    {
        PlatformAuditLog::query()->create([
            'user_id' => $request->user()->id, 'resource' => 'partner_accounts', 'record_id' => $partner->id,
            'action' => $action, 'before' => $before, 'after' => $after,
            'ip_address' => $request->ip(), 'user_agent' => substr((string) $request->userAgent(), 0, 500),
        ]);
    }

    public function showAccount(Request $request, PartnerAccount $partner): JsonResponse
    {
        $this->owner($request);
        $family = $partner->family()->with('store')->first();
        $user = $this->partnerUser($partner);
        $purchases = FamilyStorePurchase::query()->where('productive_family_id', $partner->productive_family_id)
            ->where('plan_code', PartnerAccountService::PLAN_CODE)->latest('id')->limit(20)->get();
        $logs = PlatformAuditLog::query()->where('resource', 'partner_accounts')->where('record_id', $partner->id)
            ->latest('id')->limit(100)->get();
        $actors = \App\Models\User::query()->whereIn('id', $logs->pluck('user_id')->filter())->pluck('name', 'id');

        return response()->json(['data' => $this->partners->summary($partner) + [
            'phone' => $family?->phone,
            'email' => $user?->email ?? $family?->email,
            'login' => [
                'provider' => $user?->auth_provider,
                'google_linked' => $user?->auth_provider === 'google' && filled($user?->provider_user_id),
                'last_login_at' => $user?->last_login_at?->toIso8601String(),
                'active_sessions' => $user ? $user->tokens()->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count() : 0,
            ],
            'suspended_reason' => $partner->suspended_reason,
            'zad_commission_override' => $partner->zad_commission_rate !== null ? (float) $partner->zad_commission_rate : null,
            'first_paid_at' => $partner->first_paid_at?->toIso8601String(),
            'created_at' => $partner->created_at?->toIso8601String(),
            // Counts only: by the partner contract, Zad does not see the partner's families themselves.
            'families_count' => \App\Models\PartnerFamily::query()->where('partner_account_id', $partner->id)->where('status', 'active')->count(),
            'branches_count' => \App\Models\PartnerBranch::query()->where('partner_account_id', $partner->id)->where('is_active', true)->count(),
            'purchases' => $purchases->map(fn ($p) => [
                'id' => $p->id, 'status' => $p->status, 'amount_halalas' => $p->amount_halalas,
                'coupon_code' => $p->coupon_code, 'duration_days' => $p->duration_days,
                'paid_at' => $p->paid_at?->toIso8601String(), 'created_at' => $p->created_at?->toIso8601String(),
            ]),
            'history' => $logs->map(fn ($l) => [
                'action' => $l->action, 'before' => $l->before, 'after' => $l->after,
                'by' => $actors[$l->user_id] ?? null, 'at' => $l->created_at?->toIso8601String(),
            ]),
        ]]);
    }

    /** Edit the partner's data: establishment, store name, phone and the Google email it signs in with. */
    public function updateProfile(Request $request, PartnerAccount $partner): JsonResponse
    {
        $this->owner($request);
        $data = $request->validate([
            'legal_name' => ['sometimes', 'string', 'min:2', 'max:160'],
            'unified_number' => ['sometimes', 'nullable', 'regex:/^7[0-9]{9}$/'],
            'signatory_name' => ['sometimes', 'string', 'min:2', 'max:80'],
            'store_name' => ['sometimes', 'string', 'min:2', 'max:80'],
            'phone' => ['sometimes', 'string', 'max:20'],
            'email' => ['sometimes', 'email', 'max:120'],
        ], [
            'unified_number.regex' => 'الرقم الموحد 10 أرقام يبدأ بـ 7.',
            'email.email' => 'الإيميل غير صحيح.',
            'min' => 'القيمة قصيرة.', 'max' => 'القيمة طويلة.',
        ]);
        $family = $partner->family()->with('store')->firstOrFail();
        $user = $this->partnerUser($partner);
        $before = $partner->only(['legal_name', 'unified_number', 'signatory_name'])
            + ['store_name' => $family->store?->name_ar, 'phone' => $family->phone, 'email' => $user?->email];

        DB::transaction(function () use ($data, $partner, $family, $user): void {
            $partner->update(collect($data)->only(['legal_name', 'unified_number', 'signatory_name'])
                ->map(fn ($v) => is_string($v) ? trim($v) : $v)->all());
            if (isset($data['store_name']) && $family->store) {
                $family->store->update(['name_ar' => trim($data['store_name'])]);
            }
            if (isset($data['phone'])) {
                $phone = \App\Services\App\CashierAccountService::normalizePhone($data['phone']);
                abort_unless(preg_match('/^05[0-9]{8}$/', $phone) === 1, 422, 'اكتب رقم جوال سعودي صحيح 05XXXXXXXX.');
                abort_if(\App\Models\ProductiveFamily::withTrashed()->where('phone', $phone)->whereKeyNot($family->id)->exists(),
                    422, 'هذا الجوال مسجّل بحساب ثاني.');
                $family->update(['phone' => $phone]);
                $user?->forceFill(['phone' => $phone])->save();
            }
            if (isset($data['email'])) {
                $email = strtolower(trim($data['email']));
                $holder = \App\Models\User::query()->whereRaw('LOWER(email) = ?', [$email])
                    ->when($user, fn ($q) => $q->whereKeyNot($user->id))->first();
                // A Google sign-in that never finished (no family, driver or partner) does not own the email.
                if ($holder && app(\App\Services\App\SocialAccountLinker::class)->retireEmptyGoogleUser($holder)) {
                    $holder = null;
                }
                abort_if($holder !== null
                    || \App\Models\ProductiveFamily::withTrashed()->where('email', $email)->whereKeyNot($family->id)->exists(),
                    422, 'هذا الإيميل مسجّل بحساب ثاني فعلي (أسرة أو مندوب أو شريك أو إدارة).');
                if ($user && strtolower((string) $user->email) !== $email) {
                    // The next Google sign-in with the new email links this account to that Google identity.
                    $user->forceFill(['email' => $email, 'provider_user_id' => null, 'auth_provider' => 'google'])->save();
                    $user->tokens()->delete();
                }
                $family->update(['email' => $email]);
            }
        });

        $family->refresh()->load('store');
        $this->log($request, $partner, 'profile_update', $before, $partner->fresh()->only(['legal_name', 'unified_number', 'signatory_name'])
            + ['store_name' => $family->store?->name_ar, 'phone' => $family->phone, 'email' => $this->partnerUser($partner)?->email]);

        return $this->showAccount($request, $partner->fresh());
    }

    /** Manual renewal/extension by the owner (no payment, no invoice), with a reason in the log. */
    public function extendSubscription(Request $request, PartnerAccount $partner): JsonResponse
    {
        $this->owner($request);
        $data = $request->validate([
            'days' => ['required', 'integer', 'min:1', 'max:366'],
            'reason' => ['required', 'string', 'min:3', 'max:300'],
        ], ['reason.required' => 'اكتب سبب التمديد.', 'days.*' => 'عدد الأيام من 1 إلى 366.']);
        $before = ['subscription_ends_at' => $partner->subscription_ends_at?->toIso8601String(), 'status' => $partner->status];
        $from = $partner->subscription_ends_at?->isFuture() ? $partner->subscription_ends_at : now();
        $status = $partner->status === 'suspended' ? 'suspended'
            : ($this->partners->contractSigned($partner) ? 'active' : 'pending_contract');
        $partner->update(['subscription_ends_at' => $from->copy()->addDays((int) $data['days']), 'status' => $status]);
        $this->log($request, $partner, 'subscription_extend', $before, [
            'subscription_ends_at' => $partner->subscription_ends_at?->toIso8601String(), 'status' => $partner->status,
            'days' => (int) $data['days'], 'reason' => $data['reason'],
        ]);

        return $this->showAccount($request, $partner->fresh());
    }

    /** New cashier owner PIN (shop devices). Shown once to the owner of the platform. */
    public function resetCashierPin(Request $request, PartnerAccount $partner): JsonResponse
    {
        $this->owner($request);
        $store = \App\Models\Store::query()->where('productive_family_id', $partner->productive_family_id)->firstOrFail();
        [, $pin] = app(\App\Services\App\CashierAccountService::class)->resetPin($store, null);
        $this->log($request, $partner, 'cashier_pin_reset', [], ['by_admin' => true]);

        return response()->json(['data' => ['pin' => $pin], 'message' => 'رمز الكاشير الجديد. أرسله للشريك، وما يظهر مرة ثانية.']);
    }

    /** Signs the partner out of every device (lost phone, account sharing). */
    public function logoutAll(Request $request, PartnerAccount $partner): JsonResponse
    {
        $this->owner($request);
        $count = $this->partnerUser($partner)?->tokens()->delete() ?? 0;
        $this->log($request, $partner, 'logout_all', [], ['sessions' => $count]);

        return response()->json(['message' => 'تم تسجيل خروج الشريك من كل الأجهزة.', 'data' => ['sessions' => $count]]);
    }

    /** The quarterly archives: which partners downloaded theirs and which need a call. */
    public function archives(Request $request): JsonResponse
    {
        $this->owner($request);
        $service = app(\App\Services\Partners\PartnerArchiveService::class);
        abort_unless($service->ready(), 503);
        [$qFrom, $qTo] = $service->previousQuarter();
        $from = $request->filled('from') ? (string) $request->string('from') : $qFrom->toDateString();
        $rows = \Illuminate\Support\Facades\DB::table('partner_archive_jobs as j')->join('partner_accounts as p', 'p.id', '=', 'j.partner_account_id')
            ->where('j.auto', true)->where('j.from', $from)->orderBy('j.download_count')->orderBy('p.id')
            ->get(['j.*', 'p.legal_name', 'p.status as partner_status', 'p.signatory_name']);

        return response()->json(['data' => [
            'from' => $from, 'to' => $rows->first()->to ?? $qTo->toDateString(),
            'total' => $rows->count(), 'downloaded' => $rows->where('download_count', '>', 0)->count(),
            'rows' => $rows->map(fn ($j) => $service->jobPayload($j) + ['partner_id' => $j->partner_account_id,
                'partner_name' => $j->legal_name, 'signatory' => $j->signatory_name, 'partner_status' => $j->partner_status])->values(),
        ]]);
    }

    public function subscriptions(Request $request): JsonResponse
    {
        $this->owner($request);
        $rows = FamilyStorePurchase::query()->where('plan_code', PartnerAccountService::PLAN_CODE)->latest('id')->limit(300)->get();
        $names = PartnerAccount::query()->whereIn('productive_family_id', $rows->pluck('productive_family_id'))->pluck('legal_name', 'productive_family_id');

        return response()->json(['data' => $rows->map(fn ($p) => [
            'id' => $p->id, 'partner' => $names[$p->productive_family_id] ?? null, 'status' => $p->status,
            'amount_halalas' => $p->amount_halalas, 'original_amount_halalas' => $p->original_amount_halalas,
            'discount_halalas' => $p->discount_halalas, 'coupon_code' => $p->coupon_code,
            'duration_days' => $p->duration_days, 'paid_at' => $p->paid_at?->toIso8601String(),
            'created_at' => $p->created_at?->toIso8601String(),
        ])->values()]);
    }

    // ───────────── plan and offers ─────────────

    public function plan(Request $request): JsonResponse
    {
        $this->owner($request);

        return response()->json(['data' => $this->partners->plan()]);
    }

    public function updatePlan(Request $request): JsonResponse
    {
        $this->owner($request);
        $plan = $this->partners->plan();
        abort_unless($plan !== null, 404);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:100'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'price' => ['sometimes', 'numeric', 'min:1', 'max:99999'],
            'duration_days' => ['sometimes', 'integer', 'between:1,3650'],
            'is_visible' => ['sometimes', 'boolean'],
            'features' => ['sometimes', 'array', 'list', 'max:30'],
            'features.*.id' => ['required_with:features', 'string', 'regex:/^[a-z0-9_]+$/', 'max:60', 'distinct'],
            'features.*.title' => ['required_with:features', 'string', 'max:120'],
            'offer_active' => ['sometimes', 'boolean'],
            'offer_label' => ['sometimes', 'nullable', 'string', 'max:80'],
            'compare_at_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999'],
            'default_zad_commission_rate' => ['sometimes', 'numeric', 'min:0', 'max:50'],
        ]);
        $before = $plan->toArray();
        $caps = (array) $plan->capabilities;
        foreach (['offer_active', 'offer_label', 'compare_at_price', 'default_zad_commission_rate'] as $key) {
            if (array_key_exists($key, $data)) {
                $caps[$key] = $data[$key];
                unset($data[$key]);
            }
        }
        $plan->fill($data + ['capabilities' => $caps]);
        if (isset($data['price'])) {
            $plan->price = number_format((float) $data['price'], 2, '.', '');
        }
        $plan->save();
        PlatformAuditLog::query()->create([
            'user_id' => $request->user()->id, 'resource' => 'partner_plan', 'record_id' => $plan->id,
            'action' => 'update', 'before' => $before, 'after' => $plan->fresh()->toArray(),
            'ip_address' => $request->ip(), 'user_agent' => substr((string) $request->userAgent(), 0, 500),
        ]);

        return response()->json(['data' => $plan->fresh()]);
    }

    // ───────────── partner subscription coupons ─────────────

    public function subscriptionCoupons(Request $request): JsonResponse
    {
        $this->owner($request);
        $rows = PartnerSubscriptionCoupon::query()
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->latest('id')->limit(300)->get();

        return response()->json(['data' => $rows, 'stats' => $this->subscriptionStats()]);
    }

    private function subscriptionCouponRules(?PartnerSubscriptionCoupon $coupon): array
    {
        $req = $coupon ? 'sometimes' : 'required';

        return [
            'code' => [$req, 'string', 'regex:/^[A-Za-z0-9_-]{3,30}$/',
                Rule::unique('partner_subscription_coupons', 'code')->ignore($coupon?->id)],
            'name' => [$req, 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'discount_type' => [$req, 'in:percentage,fixed'],
            'discount_value' => [$req, 'numeric', 'min:0.01', 'max:99999'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
            'max_redemptions' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000'],
            'per_partner_limit' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'audience' => ['sometimes', 'in:all,selected,new_only'],
            'partner_ids' => ['required_if:audience,selected', 'nullable', 'array', 'max:500'],
            'partner_ids.*' => ['integer', 'exists:partner_accounts,id'],
            'applies_to' => ['sometimes', 'in:any,first,renewal'],
            'duration_days' => ['sometimes', 'nullable', 'array', 'max:10'],
            'duration_days.*' => ['integer', 'between:1,3650'],
            'combinable_with_offer' => ['sometimes', 'boolean'],
            'recurring' => ['sometimes', 'boolean'],
        ];
    }

    public function storeSubscriptionCoupon(Request $request): JsonResponse
    {
        $this->owner($request);
        $data = $request->validate($this->subscriptionCouponRules(null));
        $this->assertDates($data, null);
        abort_if($data['discount_type'] === 'percentage' && (float) $data['discount_value'] > 100, 422, 'النسبة لا تتجاوز 100%.');
        $data['code'] = mb_strtoupper(trim($data['code']));
        $coupon = PartnerSubscriptionCoupon::query()->create($data + [
            'status' => 'active', 'created_by' => $request->user()->id, 'updated_by' => $request->user()->id,
        ]);
        $this->subscriptionAudit($request, $coupon, 'created', null, $coupon->toArray());

        return response()->json(['data' => $coupon], 201);
    }

    public function updateSubscriptionCoupon(Request $request, PartnerSubscriptionCoupon $coupon): JsonResponse
    {
        $this->owner($request);
        abort_if($coupon->status === 'archived', 409, 'الكوبون مؤرشف.');
        $data = $request->validate($this->subscriptionCouponRules($coupon));
        $this->assertDates($data, $coupon);
        $type = $data['discount_type'] ?? $coupon->discount_type;
        abort_if($type === 'percentage' && (float) ($data['discount_value'] ?? $coupon->discount_value) > 100, 422, 'النسبة لا تتجاوز 100%.');
        if (isset($data['code'])) {
            $data['code'] = mb_strtoupper(trim($data['code']));
        }
        $before = $coupon->toArray();
        // Purchases already paid keep their price: the discount is stored on each purchase.
        $coupon->update($data + ['updated_by' => $request->user()->id]);
        $this->subscriptionAudit($request, $coupon, 'edited', $before, $coupon->fresh()->toArray());

        return response()->json(['data' => $coupon->fresh()]);
    }

    public function subscriptionCouponStatus(Request $request, PartnerSubscriptionCoupon $coupon): JsonResponse
    {
        $this->owner($request);
        $data = $request->validate(['status' => ['required', 'in:active,inactive,archived'], 'reason' => ['nullable', 'string', 'max:300']]);
        abort_if($coupon->status === 'archived', 409, 'الكوبون مؤرشف.');
        $before = $coupon->toArray();
        $coupon->update(['status' => $data['status'], 'updated_by' => $request->user()->id]);
        $this->subscriptionAudit($request, $coupon, $data['status'] === 'active' ? 'activated' : $data['status'], $before,
            $coupon->fresh()->toArray(), $data['reason'] ?? null);

        return response()->json(['data' => $coupon->fresh()]);
    }

    public function subscriptionCouponRedemptions(Request $request, PartnerSubscriptionCoupon $coupon): JsonResponse
    {
        $this->owner($request);
        $rows = PartnerSubscriptionCouponRedemption::query()->where('coupon_id', $coupon->id)->latest('id')->limit(500)->get();
        $names = PartnerAccount::query()->whereIn('id', $rows->pluck('partner_account_id'))->pluck('legal_name', 'id');

        return response()->json(['data' => $rows->map(fn ($r) => [
            'partner' => $names[$r->partner_account_id] ?? null, 'purchase_id' => $r->purchase_id,
            'discount_halalas' => $r->discount_halalas, 'status' => $r->status, 'at' => $r->created_at?->toIso8601String(),
        ])->values()]);
    }

    private function assertDates(array $data, ?PartnerSubscriptionCoupon $coupon): void
    {
        $starts = array_key_exists('starts_at', $data) ? $data['starts_at'] : $coupon?->starts_at;
        $ends = array_key_exists('ends_at', $data) ? $data['ends_at'] : $coupon?->ends_at;
        if ($starts && $ends && \Carbon\Carbon::parse($ends)->lte(\Carbon\Carbon::parse($starts))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['ends_at' => ['تاريخ النهاية لازم يكون بعد البداية.']]);
        }
    }

    private function subscriptionStats(): array
    {
        $redeemed = PartnerSubscriptionCouponRedemption::query()->where('status', 'redeemed');
        $purchaseIds = (clone $redeemed)->pluck('purchase_id');

        return [
            'active' => PartnerSubscriptionCoupon::query()->where('status', 'active')->count(),
            'uses' => (clone $redeemed)->count(),
            'subscriptions' => $purchaseIds->unique()->count(),
            'discount_total_halalas' => (int) (clone $redeemed)->sum('discount_halalas'),
            'net_revenue_halalas' => (int) FamilyStorePurchase::query()->whereIn('id', $purchaseIds)->sum('amount_halalas'),
        ];
    }

    private function subscriptionAudit(Request $request, PartnerSubscriptionCoupon $coupon, string $action, ?array $before, ?array $after, ?string $reason = null): void
    {
        PartnerCouponAudit::query()->create([
            'coupon_type' => 'subscription', 'coupon_id' => $coupon->id, 'partner_account_id' => null,
            'actor_id' => $request->user()->id, 'actor_role' => 'admin', 'action' => $action,
            'before' => $before, 'after' => $after, 'reason' => $reason, 'ip_address' => $request->ip(),
        ]);
    }

    // ───────────── partner store coupons ─────────────

    public function storeCoupons(Request $request): JsonResponse
    {
        $this->owner($request);
        $status = (string) $request->query('status', '');
        $rows = PartnerStoreCoupon::query()->with(['partner', 'store'])
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->when($request->query('partner_id'), fn ($q, $id) => $q->where('partner_account_id', (int) $id))
            ->orderByRaw("CASE WHEN status = 'pending_review' THEN 0 ELSE 1 END")->latest('updated_at')->limit(300)->get();

        return response()->json([
            'data' => $rows->map(fn ($c) => $this->storeCouponPayload($c))->values(),
            'pending_count' => PartnerStoreCoupon::query()->where('status', 'pending_review')->count(),
            'stats' => $this->storeStats(),
        ]);
    }

    public function showStoreCoupon(Request $request, PartnerStoreCoupon $coupon): JsonResponse
    {
        $this->owner($request);
        $coupon->load(['partner', 'store']);

        return response()->json(['data' => $this->storeCouponPayload($coupon) + [
            'audits' => PartnerCouponAudit::query()->where('coupon_type', 'store')->where('coupon_id', $coupon->id)
                ->latest('id')->limit(200)->get(),
            'usages' => PartnerStoreCouponUsage::query()->where('coupon_id', $coupon->id)->latest('id')->limit(100)
                ->get(['order_ref', 'subtotal_halalas', 'discount_halalas', 'status', 'created_at']),
            'margin_rate' => $coupon->partner ? $this->storeCoupons->marginRate($coupon->partner) : null,
        ]]);
    }

    public function storeCouponAction(Request $request, PartnerStoreCoupon $coupon, string $action): JsonResponse
    {
        $this->owner($request);
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'changes' => ['sometimes', 'array'],
            'changes.code' => ['sometimes', 'string', 'max:30'],
            'changes.name' => ['sometimes', 'string', 'max:120'],
            'changes.discount_type' => ['sometimes', 'in:percentage,fixed'],
            'changes.discount_value' => ['sometimes', 'numeric', 'min:0.01', 'max:100000'],
            'changes.product_ids' => ['sometimes', 'nullable', 'array'],
            'changes.category_ids' => ['sometimes', 'nullable', 'array'],
            'changes.min_order_halalas' => ['sometimes', 'integer', 'min:0'],
            'changes.starts_at' => ['sometimes', 'nullable', 'date'],
            'changes.ends_at' => ['sometimes', 'nullable', 'date'],
            'changes.max_uses' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'changes.per_customer_limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $admin = $request->user();
        $coupon = match ($action) {
            'approve' => $this->storeCoupons->adminApprove($coupon, $admin, $data['changes'] ?? null, $data['reason'] ?? null, $request->ip()),
            'edit' => $this->storeCoupons->adminEdit($coupon, $admin, $data['changes'] ?? [], $data['reason'] ?? null, $request->ip()),
            'reject', 'request_changes', 'suspend', 'reactivate', 'archive'
                => $this->storeCoupons->adminDecide($coupon, $admin, $action, $data['reason'] ?? null, $request->ip()),
            default => abort(404),
        };

        return response()->json(['data' => $this->storeCouponPayload($coupon->load(['partner', 'store']))]);
    }

    private function storeCouponPayload(PartnerStoreCoupon $c): array
    {
        $creator = $c->created_by ? \App\Models\User::query()->whereKey($c->created_by)->value('name') : null;

        return [
            'id' => $c->id, 'code' => $c->code, 'name' => $c->name,
            'partner' => ['id' => $c->partner?->id, 'name' => $c->partner?->legal_name],
            'store' => ['id' => $c->store?->id, 'name' => $c->store?->name_ar, 'logo' => $c->store?->logo_url ?? null],
            'discount_type' => $c->discount_type, 'discount_value' => (float) $c->discount_value,
            'product_ids' => $c->product_ids ?? [], 'category_ids' => $c->category_ids ?? [],
            'min_order_halalas' => $c->min_order_halalas, 'max_uses' => $c->max_uses, 'per_customer_limit' => $c->per_customer_limit,
            'starts_at' => $c->starts_at?->toIso8601String(), 'ends_at' => $c->ends_at?->toIso8601String(),
            'status' => $c->status, 'display_status' => $this->storeCoupons->displayStatus($c),
            'review_reason' => $c->review_reason, 'pending_admin_changes' => $c->pending_admin_changes,
            'used_count' => $c->used_count, 'sales_total_halalas' => $c->sales_total_halalas,
            'discount_total_halalas' => $c->discount_total_halalas, 'created_by' => $creator,
            'created_at' => $c->created_at?->toIso8601String(), 'updated_at' => $c->updated_at?->toIso8601String(),
        ];
    }

    private function storeStats(): array
    {
        $by = PartnerStoreCoupon::query()->select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status');
        $live = PartnerStoreCoupon::query()->where('status', 'approved')
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->count();
        // Qualified: the same query is joined with partner_store_coupons, which also has a status.
        $usage = PartnerStoreCouponUsage::query()->where('partner_store_coupon_usages.status', 'redeemed');
        $sales = (int) (clone $usage)->sum(DB::raw('partner_store_coupon_usages.subtotal_halalas - partner_store_coupon_usages.discount_halalas'));
        $discounts = (int) (clone $usage)->sum('partner_store_coupon_usages.discount_halalas');
        // ZAD Sync's commission is priced before the coupon, so it is computed on the full subtotal.
        $zad = 0;
        $rows = (clone $usage)->join('partner_store_coupons as c', 'c.id', '=', 'partner_store_coupon_usages.coupon_id')
            ->get(['partner_store_coupon_usages.subtotal_halalas', 'partner_store_coupon_usages.discount_halalas', 'c.partner_account_id']);
        $partners = PartnerAccount::query()->whereIn('id', $rows->pluck('partner_account_id')->unique())->get()->keyBy('id');
        $partnerNet = 0;
        foreach ($rows as $row) {
            $partner = $partners[$row->partner_account_id];
            $lineZad = (int) round($row->subtotal_halalas * (float) $this->partners->zadCommissionRate($partner) / 100);
            $familyDue = $row->subtotal_halalas - (int) round($row->subtotal_halalas * (float) $partner->partner_commission_rate / 100);
            $zad += $lineZad;
            $partnerNet += $row->subtotal_halalas - $row->discount_halalas - $familyDue - $lineZad;
        }

        return [
            'pending' => (int) ($by['pending_review'] ?? 0), 'approved' => (int) ($by['approved'] ?? 0),
            'rejected' => (int) ($by['rejected'] ?? 0), 'active' => $live,
            'sales_halalas' => $sales, 'discount_halalas' => $discounts, 'zad_commission_halalas' => $zad,
            'partner_net_halalas' => $partnerNet,
        ];
    }

    public function audits(Request $request): JsonResponse
    {
        $this->owner($request);
        $rows = PartnerCouponAudit::query()
            ->when($request->query('coupon_type'), fn ($q, $t) => $q->where('coupon_type', $t))
            ->when($request->query('partner_id'), fn ($q, $id) => $q->where('partner_account_id', (int) $id))
            ->latest('id')->limit(300)->get();
        $names = \App\Models\User::query()->whereIn('id', $rows->pluck('actor_id')->filter())->pluck('name', 'id');

        return response()->json(['data' => $rows->map(fn ($a) => $a->toArray() + ['actor_name' => $names[$a->actor_id] ?? null])->values()]);
    }

    // ───────────── governance: agency contracts issued by partners ─────────────

    public function agencyOverview(Request $request): JsonResponse
    {
        $this->owner($request);
        $agency = app(\App\Services\Partners\PartnerAgencyService::class);

        return response()->json(['data' => PartnerAccount::query()->latest('id')->limit(200)->get()->map(function (PartnerAccount $p) use ($agency) {
            $published = $agency->published($p);

            return [
                'partner_id' => $p->id, 'legal_name' => $p->legal_name,
                'published_version' => $published?->version, 'published_at' => $published?->published_at?->toIso8601String(),
                'active_families' => \App\Models\PartnerFamily::query()->where('partner_account_id', $p->id)->where('status', 'active')->count(),
                'signed_current' => $published ? \App\Models\PartnerAgencySignature::query()->where('partner_agency_template_id', $published->id)->where('status', 'signed')->count() : 0,
                'revoked' => \App\Models\PartnerAgencySignature::query()->where('partner_account_id', $p->id)->where('status', 'revoked')->count(),
            ];
        })]);
    }

    public function agencyForPartner(Request $request, PartnerAccount $partner): JsonResponse
    {
        $this->owner($request);
        $agency = app(\App\Services\Partners\PartnerAgencyService::class);

        return response()->json(['data' => [
            'partner' => ['id' => $partner->id, 'legal_name' => $partner->legal_name],
            'versions' => \App\Models\PartnerAgencyTemplate::query()->where('partner_account_id', $partner->id)
                ->orderByDesc('version')->get()->map(fn ($t) => $agency->templatePayload($t)),
            'signatures' => \App\Models\PartnerAgencySignature::query()->where('partner_account_id', $partner->id)
                ->latest('id')->limit(500)->get()->map(fn ($s) => $agency->signaturePayload($s)),
        ]]);
    }

    public function agencySignature(Request $request, int $signature): JsonResponse
    {
        $this->owner($request);
        $row = \App\Models\PartnerAgencySignature::query()->findOrFail($signature);

        return response()->json(['data' => app(\App\Services\Partners\PartnerAgencyService::class)->signaturePayload($row, true)]);
    }
}
