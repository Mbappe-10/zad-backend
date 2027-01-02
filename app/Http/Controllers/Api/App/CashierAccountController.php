<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureDashboardToken;
use App\Models\AppProfile;
use App\Models\Store;
use App\Models\User;
use App\Services\App\CashierAccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** «كاشير فقط»: register a cashier without a market store, and sign in with phone + PIN. */
class CashierAccountController extends Controller
{
    public function __construct(private readonly CashierAccountService $accounts) {}

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'store_name' => ['required', 'string', 'min:2', 'max:80'],
            'owner_name' => ['required', 'string', 'min:2', 'max:80'],
            'phone' => ['required', 'string', 'max:20'],
            'email' => ['required', 'email', 'max:120'],
            'pin' => ['required', 'digits:4', 'confirmed'],
            'start' => ['sometimes', 'in:trial,subscribe'],
        ] + self::TAX_RULES, [
            'pin.digits' => 'الرمز 4 أرقام.',
            'pin.confirmed' => 'الرمزين مو متطابقين.',
        ] + self::TAX_MESSAGES);
        $phone = CashierAccountService::normalizePhone($data['phone']);
        abort_unless(preg_match('/^05[0-9]{8}$/', $phone) === 1, 422, 'اكتب رقم جوال سعودي صحيح 05XXXXXXXX.');

        [$user, $profile, $store] = $this->accounts->register($data);

        return $this->session($user, $profile, $store, true, ($data['start'] ?? 'trial') === 'trial'
            ? 'تم تسجيل الكاشير. عندك تجربة مجانية، ابدأ أضف منتجاتك.'
            : 'تم تسجيل الكاشير. كمّل الدفع عشان يتفعّل اشتراكك.', 201);
    }

    /** Optional at sign-up: the tax number and the legal name on tax invoices (can be added later in the settings). */
    private const TAX_RULES = [
        'vat_number' => ['nullable', 'regex:/^3\d{13}3$/'],
        'tax_trade_name' => ['nullable', 'string', 'max:150'],
    ];

    private const TAX_MESSAGES = ['vat_number.regex' => 'الرقم الضريبي 15 رقم، يبدأ بـ 3 وينتهي بـ 3.'];

    /** «كاشير مستقل» with Google: the signed-in owner adds the shop (no email or PIN needed; the PIN is for shop devices). */
    public function complete(Request $request): JsonResponse
    {
        $data = $request->validate([
            'store_name' => ['required', 'string', 'min:2', 'max:80'],
            'owner_name' => ['required', 'string', 'min:2', 'max:80'],
            'phone' => ['required', 'string', 'max:20'],
            'pin' => ['nullable', 'digits:4'],
            'start' => ['sometimes', 'in:trial,subscribe'],
        ] + self::TAX_RULES, ['pin.digits' => 'الرمز 4 أرقام.'] + self::TAX_MESSAGES);
        $phone = CashierAccountService::normalizePhone($data['phone']);
        abort_unless(preg_match('/^05[0-9]{8}$/', $phone) === 1, 422, 'اكتب رقم جوال سعودي صحيح 05XXXXXXXX.');
        [$user, $profile, $store] = $this->accounts->registerForUser($request->user(), $data);

        return $this->session($user, $profile, $store, true, ($data['start'] ?? 'trial') === 'trial'
            ? 'تم تسجيل الكاشير. عندك تجربة مجانية، ابدأ أضف منتجاتك.'
            : 'تم تسجيل الكاشير. كمّل الدفع عشان يتفعّل اشتراكك.', 201);
    }

    /** Public: what the «كاشير فقط» page shows before sign-up (price, trial, Pro features). */
    public function offer(\App\Services\App\CashierZadService $cashier): JsonResponse
    {
        $s = $cashier->settings();

        return response()->json(['data' => [
            'name' => $s['name'],
            'price' => $s['price'],
            'compare_at_price' => $s['compare_at_price'],
            'duration_days' => $s['duration_days'],
            'periods' => $cashier->offers($s),
            'trial_enabled' => $s['trial_enabled'],
            'trial_days' => $s['trial_days'],
            'selling_enabled' => $s['selling_enabled'],
            'features' => collect($s['features'])->filter(fn ($f) => $f['pro'])->pluck('label')->values(),
        ]]);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:20'],
            'pin' => ['required', 'digits:4'],
        ], ['pin.digits' => 'الرمز 4 أرقام.']);

        [$user, $profile, $store] = $this->accounts->login($data['phone'], $data['pin']);

        return $this->session($user, $profile, $store, false, 'أهلاً فيك، تم الدخول.');
    }

    private function session(User $user, AppProfile $profile, Store $store, bool $new, string $message, int $status = 200): JsonResponse
    {
        $token = $user->createToken(
            EnsureDashboardToken::appTokenName('zad-cashier-pin'),
            ['*'],
            EnsureDashboardToken::appSessionExpiry($user),
        )->plainTextToken;

        return response()->json([
            'message' => $message,
            'is_new_user' => $new,
            'token' => $token,
            'cashier_only' => CashierAccountService::isCashierOnly($store),
            'store' => ['id' => $store->id, 'name' => $store->name_ar],
            'user' => [
                'id' => $user->id,
                'name' => $user->displayName('ar'),
                'email' => $user->email,
                'auth_provider' => $user->auth_provider,
                'roles' => $profile->roles ?? [],
                'active_mode' => $profile->active_mode,
                'productive_family_id' => $profile->productive_family_id,
                'driver_id' => $profile->driver_id,
            ],
            'next_step' => 'dashboard',
        ], $status);
    }
}
