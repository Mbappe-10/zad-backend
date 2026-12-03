<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureDashboardToken;
use App\Models\AppProfile;
use App\Models\FamilyStorePurchase;
use App\Models\PartnerAccount;
use App\Models\PartnerStoreCoupon;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\User;
use App\Services\App\CashierAccountService;
use App\Services\App\FamilyStorePurchaseService;
use App\Services\Partners\PartnerAccountService;
use App\Services\Partners\PartnerStoreCouponService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * «حساب شريك» in the app: join, pay the partner plan with a partner subscription coupon,
 * and manage the store's own coupons. Every query is scoped to the signed-in partner.
 */
class PartnerAppController extends Controller
{
    public function __construct(
        private readonly PartnerAccountService $partners,
        private readonly PartnerStoreCouponService $storeCoupons,
        private readonly FamilyStorePurchaseService $purchases,
        private readonly CashierAccountService $cashierAccounts,
    ) {}

    /** Public: price and offer straight from the admin-managed plan. */
    public function offer(): JsonResponse
    {
        $plan = $this->partners->plan();
        abort_unless($plan && $plan->is_visible, 404, 'حساب الشريك غير متاح حالياً.');

        return response()->json(['data' => [
            'name' => $plan->name,
            'description' => $plan->description,
            'price' => (string) $plan->price,
            'price_halalas' => (int) round((float) $plan->price * 100),
            'duration_days' => (int) $plan->duration_days,
            'features' => collect((array) $plan->features)->pluck('title')->filter()->values(),
            'offer_active' => (bool) data_get($plan->capabilities, 'offer_active', false),
            'offer_label' => data_get($plan->capabilities, 'offer_label'),
            'compare_at_price' => data_get($plan->capabilities, 'compare_at_price'),
            'contract_published' => $this->partners->publishedContract() !== null,
        ]]);
    }

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'legal_name' => ['required', 'string', 'min:2', 'max:160'],
            'unified_number' => ['nullable', 'regex:/^7[0-9]{9}$/'],
            'store_name' => ['required', 'string', 'min:2', 'max:80'],
            'owner_name' => ['required', 'string', 'min:2', 'max:80'],
            'phone' => ['required', 'string', 'max:20'],
            'email' => ['required', 'email', 'max:120'],
            'pin' => ['required', 'digits:4', 'confirmed'],
        ], [
            'unified_number.regex' => 'الرقم الموحد 10 أرقام يبدأ بـ 7.',
            'pin.digits' => 'الرمز 4 أرقام.',
            'pin.confirmed' => 'الرمزين مو متطابقين.',
        ]);
        $phone = CashierAccountService::normalizePhone($data['phone']);
        abort_unless(preg_match('/^05[0-9]{8}$/', $phone) === 1, 422, 'اكتب رقم جوال سعودي صحيح 05XXXXXXXX.');
        abort_unless($this->partners->plan()?->is_visible, 403, 'حساب الشريك غير متاح حالياً.');

        [$user, $profile, $store, $partner] = $this->partners->register($data);

        return $this->session($user, $profile, $store, $partner, 'تم تسجيل حساب الشريك. الخطوة الجاية: توقيع العقد.', 201);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:20'], 'pin' => ['required', 'digits:4']],
            ['pin.digits' => 'الرمز 4 أرقام.']);
        [$user, $profile, $store] = $this->cashierAccounts->login($data['phone'], $data['pin'], lockout: false);
        $partner = PartnerAccount::query()->where('productive_family_id', $profile->productive_family_id)->first();
        abort_unless($partner !== null, 404, 'هذا الرقم مو حساب شريك.');

        return $this->session($user, $profile, $store, $partner, 'أهلاً فيك، تم الدخول.');
    }

    public function me(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $this->partners->syncStatusAfterContract($partner);
        $latest = FamilyStorePurchase::query()->where('productive_family_id', $partner->productive_family_id)
            ->where('plan_code', PartnerAccountService::PLAN_CODE)->latest('id')->first();

        return response()->json(['data' => $this->partners->summary($partner->fresh()) + [
            'latest_purchase' => $latest ? [
                'id' => $latest->id, 'status' => $latest->status, 'amount_halalas' => $latest->amount_halalas,
                'original_amount_halalas' => $latest->original_amount_halalas, 'discount_halalas' => $latest->discount_halalas,
                'coupon_code' => $latest->coupon_code, 'paid_at' => $latest->paid_at?->toIso8601String(),
            ] : null,
        ]]);
    }

    /** The partner's own commission on its families' products. Needed to cap store coupons. */
    public function updateCommission(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $data = $request->validate(['partner_commission_rate' => ['required', 'numeric', 'min:0', 'max:60']]);
        $before = $partner->only(['partner_commission_rate']);
        $partner->update(['partner_commission_rate' => round((float) $data['partner_commission_rate'], 2)]);
        \App\Models\PlatformAuditLog::query()->create([
            'user_id' => $request->user()->id, 'resource' => 'partner_accounts', 'record_id' => $partner->id,
            'action' => 'partner_commission', 'before' => $before, 'after' => $partner->only(['partner_commission_rate']),
            'ip_address' => $request->ip(), 'user_agent' => substr((string) $request->userAgent(), 0, 500),
        ]);

        return response()->json(['data' => $this->partners->summary($partner->fresh())]);
    }

    /** «هل لديك كوبون خصم؟» — priced on the server, with or without a code. */
    public function quote(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $data = $request->validate(['coupon' => ['sometimes', 'nullable', 'string', 'max:40']]);
        $family = ProductiveFamily::query()->findOrFail($partner->productive_family_id);
        $quote = $this->purchases->quote($family, PartnerAccountService::PLAN_CODE, $data['coupon'] ?? null);

        return response()->json(['data' => [
            'coupon' => $quote['coupon']?->code,
            'original_halalas' => $quote['original_halalas'],
            'discount_halalas' => $quote['discount_halalas'],
            'final_halalas' => $quote['final_halalas'],
        ]]);
    }

    // ───────────── store coupons ─────────────

    public function coupons(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $rows = PartnerStoreCoupon::query()->where('partner_account_id', $partner->id)
            ->where('status', '!=', 'archived')->latest('id')->limit(200)->get();

        return response()->json([
            'data' => $rows->map(fn ($c) => $this->couponPayload($c))->values(),
            'margin_rate' => $this->storeCoupons->marginRate($partner),
        ]);
    }

    public function storeCoupon(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        abort_if($partner->status === 'suspended', 403, 'حساب الشريك موقوف.');
        $data = $this->couponInput($request, true);
        $coupon = $this->storeCoupons->partnerCreate($partner, $this->store($partner), $request->user(), $data,
            (bool) ($data['submit'] ?? true), $request->ip());

        return response()->json(['data' => $this->couponPayload($coupon)], 201);
    }

    public function updateCoupon(Request $request, int $coupon): JsonResponse
    {
        $row = $this->ownCoupon($request, $coupon);
        $data = $this->couponInput($request, false);
        $row = $this->storeCoupons->partnerUpdate($row, $request->user(), $data, (bool) ($data['submit'] ?? false), $request->ip());

        return response()->json(['data' => $this->couponPayload($row)]);
    }

    public function couponAction(Request $request, int $coupon, string $action): JsonResponse
    {
        $row = $this->ownCoupon($request, $coupon);
        $row = match ($action) {
            'submit' => $this->storeCoupons->partnerResubmit($row, $request->user(), $request->ip()),
            'stop' => $this->storeCoupons->partnerStop($row, $request->user(), $request->ip()),
            'accept-changes' => $this->storeCoupons->partnerConsent($row, $request->user(), true, $request->ip()),
            'decline-changes' => $this->storeCoupons->partnerConsent($row, $request->user(), false, $request->ip()),
            default => abort(404),
        };

        return response()->json(['data' => $this->couponPayload($row)]);
    }

    public function couponHistory(Request $request, int $coupon): JsonResponse
    {
        $row = $this->ownCoupon($request, $coupon);

        return response()->json(['data' => \App\Models\PartnerCouponAudit::query()->where('coupon_type', 'store')
            ->where('coupon_id', $row->id)->latest('id')->limit(100)->get()
            ->map(fn ($a) => ['action' => $a->action, 'by' => $a->actor_role === 'admin' ? 'إدارة زاد سينك' : 'أنت',
                'reason' => $a->reason, 'at' => $a->created_at?->toIso8601String()])->values()]);
    }

    // ───────────── helpers ─────────────

    private function couponInput(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        // Arabic-Indic digits typed on an Arabic keyboard («٢٠») are read as normal digits.
        $digits = fn ($v) => is_string($v) ? strtr($v, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.', '،' => ',']) : $v;
        foreach (['discount_value', 'min_order_halalas', 'max_uses', 'per_customer_limit'] as $key) {
            if ($request->has($key)) {
                $request->merge([$key => $digits($request->input($key))]);
            }
        }

        return $request->validate([
            'code' => [$req, 'string', 'max:30'],
            'name' => [$req, 'string', 'max:120'],
            'discount_type' => [$req, 'in:percentage,fixed'],
            'discount_value' => [$req, 'numeric', 'min:0.01', 'max:100000'],
            'product_ids' => ['sometimes', 'nullable', 'array', 'max:500'],
            'product_ids.*' => ['integer'],
            'category_ids' => ['sometimes', 'nullable', 'array', 'max:100'],
            'category_ids.*' => ['integer'],
            'min_order_halalas' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
            'max_uses' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000'],
            'per_customer_limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'submit' => ['sometimes', 'boolean'],
        ], [
            'code.required' => 'اكتب كود الكوبون.',
            'name.required' => 'اكتب اسم العرض.',
            'discount_value.required' => 'اكتب قيمة الخصم.',
            'discount_value.numeric' => 'قيمة الخصم لازم تكون رقم.',
            'discount_value.min' => 'قيمة الخصم لازم تكون أكبر من صفر.',
            'min_order_halalas.integer' => 'الحد الأدنى للطلب لازم يكون رقم.',
            'max_uses.integer' => 'عدد الاستخدامات لازم يكون رقم.',
            'max_uses.min' => 'عدد الاستخدامات واحد على الأقل.',
            'per_customer_limit.integer' => 'الاستخدام لكل عميل لازم يكون رقم.',
            'per_customer_limit.min' => 'الاستخدام لكل عميل واحد على الأقل.',
            'starts_at.date' => 'تاريخ البداية غير صحيح.',
            'ends_at.date' => 'تاريخ النهاية غير صحيح.',
        ]);
    }

    private function couponPayload(PartnerStoreCoupon $c): array
    {
        return [
            'id' => $c->id, 'code' => $c->code, 'name' => $c->name,
            'discount_type' => $c->discount_type, 'discount_value' => (float) $c->discount_value,
            'product_ids' => $c->product_ids ?? [], 'category_ids' => $c->category_ids ?? [],
            'min_order_halalas' => $c->min_order_halalas,
            'starts_at' => $c->starts_at?->toIso8601String(), 'ends_at' => $c->ends_at?->toIso8601String(),
            'max_uses' => $c->max_uses, 'per_customer_limit' => $c->per_customer_limit,
            'status' => $this->storeCoupons->displayStatus($c), 'review_reason' => $c->review_reason,
            'pending_admin_changes' => $c->pending_admin_changes,
            'used_count' => $c->used_count, 'sales_total_halalas' => $c->sales_total_halalas,
            'discount_total_halalas' => $c->discount_total_halalas,
            'updated_at' => $c->updated_at?->toIso8601String(),
        ];
    }

    private function partner(Request $request): PartnerAccount
    {
        $partner = $this->partners->forUser($request->user());
        abort_unless($partner !== null, 403, 'هذه الصفحة لحسابات الشركاء فقط.');

        return $partner;
    }

    private function store(PartnerAccount $partner): Store
    {
        return Store::query()->where('productive_family_id', $partner->productive_family_id)->firstOrFail();
    }

    /** 404 for any coupon that is not this partner's: another partner's ids are never confirmed to exist. */
    private function ownCoupon(Request $request, int $id): PartnerStoreCoupon
    {
        return PartnerStoreCoupon::query()->whereKey($id)
            ->where('partner_account_id', $this->partner($request)->id)->firstOrFail();
    }

    private function session(User $user, AppProfile $profile, Store $store, PartnerAccount $partner, string $message, int $status = 200): JsonResponse
    {
        $token = $user->createToken(EnsureDashboardToken::appTokenName('zad-partner-pin'), ['*'],
            EnsureDashboardToken::appSessionExpiry())->plainTextToken;

        return response()->json([
            'message' => $message,
            'token' => $token,
            'partner' => $this->partners->summary($partner),
            'store' => ['id' => $store->id, 'name' => $store->name_ar],
            'user' => [
                'id' => $user->id, 'name' => $user->displayName('ar'), 'email' => $user->email,
                'auth_provider' => $user->auth_provider, 'roles' => $profile->roles ?? [],
                'active_mode' => $profile->active_mode, 'productive_family_id' => $profile->productive_family_id,
                'driver_id' => $profile->driver_id,
            ],
            'next_step' => 'dashboard',
        ], $status);
    }
}
