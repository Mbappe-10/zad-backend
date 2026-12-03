<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\PartnerAccount;
use App\Models\PartnerBranch;
use App\Models\PartnerFamily;
use App\Services\Partners\PartnerFamilyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Family portal: a productive family joins a partner from its invite link and signs in
 * with phone + PIN. It sees the partner's brand only; it never sees the partner's other families.
 */
class PartnerFamilyPortalController extends Controller
{
    public function __construct(private readonly PartnerFamilyService $families) {}

    public function invite(string $token): JsonResponse
    {
        $invite = $this->families->resolveInvite($token);
        $partner = PartnerAccount::query()->findOrFail($invite->partner_account_id);

        return response()->json(['data' => [
            'brand' => $this->families->brand($partner),
            'branches' => PartnerBranch::query()->where('partner_account_id', $partner->id)->where('is_active', true)
                ->orderBy('name')->get(['id', 'name', 'city']),
        ]]);
    }

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'invite' => ['required', 'string', 'size:32', 'alpha_num'],
            'owner_name' => ['required', 'string', 'min:2', 'max:80'],
            'store_name' => ['required', 'string', 'min:2', 'max:80'],
            'phone' => ['required', 'regex:/^(05[0-9]{8}|9665[0-9]{8}|\+9665[0-9]{8})$/'],
            'national_id' => ['required', 'regex:/^[12][0-9]{9}$/'],
            'fl_number' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9\-]+$/'],
            'city' => ['nullable', 'string', 'max:60'],
            'branch_id' => ['nullable', 'integer'],
            'pin' => ['required', 'digits:4', 'confirmed'],
            'consent' => ['accepted'],
        ], [
            'required' => 'هذا الحقل مطلوب.',
            'phone.regex' => 'رقم الجوال لازم يبدأ بـ 05 ويكون 10 أرقام.',
            'national_id.regex' => 'رقم الهوية أو الإقامة 10 أرقام ويبدأ بـ 1 أو 2.',
            'fl_number.regex' => 'رقم وثيقة العمل الحر غير صحيح.',
            'pin.digits' => 'الرمز 4 أرقام.',
            'pin.confirmed' => 'تأكيد الرمز ما يطابق.',
            'consent.accepted' => 'لازم توافق على حفظ بياناتك عند الشريك.',
            'min' => 'القيمة قصيرة.',
            'max' => 'القيمة طويلة.',
            'invite.*' => 'رابط الدعوة غير صالح.',
        ]);
        $invite = $this->families->resolveInvite($data['invite']);
        $family = $this->families->register($invite, $data, $request->ip());

        return $this->session($request, $family, 'تم تسجيلك. الشريك يراجع طلبك ويفعّله.', 201);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:20'],
            'pin' => ['required', 'digits:4'],
            'family_id' => ['nullable', 'integer'],
        ], ['required' => 'هذا الحقل مطلوب.', 'pin.digits' => 'الرمز 4 أرقام.']);
        $result = $this->families->login($data['phone'], $data['pin'], $data['family_id'] ?? null);
        if (is_array($result)) {
            return response()->json(['message' => 'رقمك مسجّل عند أكثر من شريك. اختر الشريك.', 'choose' => $result], 409);
        }

        return $this->session($request, $result, 'أهلاً فيك.');
    }

    public function me(Request $request): JsonResponse
    {
        $family = $this->family($request);

        return response()->json(['data' => $this->families->payload($family, false) + [
            'partner' => $this->families->brand(PartnerAccount::query()->findOrFail($family->partner_account_id)),
        ]]);
    }

    public function changePin(Request $request): JsonResponse
    {
        $family = $this->family($request);
        $data = $request->validate([
            'current_pin' => ['required', 'digits:4'],
            'pin' => ['required', 'digits:4', 'confirmed', 'different:current_pin'],
        ], [
            'required' => 'هذا الحقل مطلوب.', 'digits' => 'الرمز 4 أرقام.',
            'pin.confirmed' => 'تأكيد الرمز ما يطابق.', 'pin.different' => 'اختر رمز جديد غير القديم.',
        ]);
        if (! Hash::check($data['current_pin'], $family->pin_hash)) {
            throw ValidationException::withMessages(['current_pin' => ['الرمز الحالي غلط.']]);
        }
        $family->forceFill(['pin_hash' => Hash::make($data['pin'])])->save();
        $this->families->audit(PartnerAccount::query()->findOrFail($family->partner_account_id), $family, 'family', $family->id,
            'pin_changed', null, null, $request->ip());

        return response()->json(['message' => 'تم تغيير الرمز.']);
    }

    public function logout(Request $request): JsonResponse
    {
        $this->families->revokeToken((string) $request->bearerToken());

        return response()->json(['message' => 'تم تسجيل الخروج.']);
    }

    private function family(Request $request): PartnerFamily
    {
        return $request->attributes->get('partner_family');
    }

    private function session(Request $request, PartnerFamily $family, string $message, int $status = 200): JsonResponse
    {
        $token = $this->families->openSession($family, $request->ip(), $request->userAgent());

        return response()->json([
            'message' => $message,
            'token' => $token,
            'family' => $this->families->payload($family, false),
            'partner' => $this->families->brand(PartnerAccount::query()->findOrFail($family->partner_account_id)),
        ], $status);
    }
}
