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
    public function __construct(
        private readonly PartnerFamilyService $families,
        private readonly \App\Services\Partners\PartnerAgencyService $agency,
    ) {}

    /** «عقدي»: the partner's published agency contract with my data filled in, and my signed copies. */
    public function contract(Request $request): JsonResponse
    {
        $family = $this->family($request);
        $template = $this->agency->published($family->partner_account_id);
        $mine = \App\Models\PartnerAgencySignature::query()->where('partner_family_id', $family->id)->latest('id')->get();
        $current = $template ? $mine->firstWhere('partner_agency_template_id', $template->id) : null;

        return response()->json(['data' => [
            'current' => $template ? [
                'version' => $template->version, 'title' => $template->title,
                'body' => $this->agency->render($template, $family), 'partner_party' => $template->partner_party,
                'stamp' => $template->stamp, 'logo' => $template->logo,
            ] : null,
            'signed' => $current ? $this->agency->signaturePayload($current, true) : null,
            'needs_signature' => $template !== null && $current === null && $family->status === 'active',
            'history' => $mine->map(fn ($s) => $this->agency->signaturePayload($s))->values(),
        ]]);
    }

    public function signContract(Request $request): JsonResponse
    {
        $family = $this->family($request);
        $data = $request->validate([
            'signature' => ['required', 'string', 'max:400000'],
            'accepted' => ['accepted'],
        ], ['accepted.accepted' => 'الموافقة على بنود العقد مطلوبة.', 'signature.required' => 'التوقيع مطلوب.']);
        $row = $this->agency->sign($family, $data['signature'], $request->ip());
        $this->families->audit(PartnerAccount::query()->findOrFail($family->partner_account_id), $family, 'family', $family->id,
            'agency_signed', ['contract' => [null, $row->contract_number]], null, $request->ip());

        return response()->json(['data' => $this->agency->signaturePayload($row, true), 'message' => 'تم توقيع العقد.']);
    }

    /** «بياناتي»: the family updates its own store data. Phone and ID change only through the partner. */
    public function updateMe(Request $request): JsonResponse
    {
        $family = $this->family($request);
        $data = $request->validate([
            'owner_name' => ['sometimes', 'string', 'min:2', 'max:80'],
            'store_name' => ['sometimes', 'string', 'min:2', 'max:80'],
            'city' => ['sometimes', 'nullable', 'string', 'max:60'],
            'fl_number' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9\-]+$/'],
            'branch_id' => ['sometimes', 'nullable', 'integer'],
            'vat_number' => ['sometimes', 'nullable', 'regex:/^3[0-9]{13}3$/'],
        ], ['min' => 'القيمة قصيرة.', 'max' => 'القيمة طويلة.', 'fl_number.regex' => 'رقم وثيقة العمل الحر غير صحيح.',
            'vat_number.regex' => 'الرقم الضريبي 15 رقم يبدأ وينتهي بـ 3.']);
        if (array_key_exists('branch_id', $data)) {
            $data['partner_branch_id'] = $data['branch_id'];
            unset($data['branch_id']);
        }
        $partner = PartnerAccount::query()->findOrFail($family->partner_account_id);
        $changes = [];
        if (isset($data['partner_branch_id']) && ! PartnerBranch::query()->whereKey($data['partner_branch_id'])
            ->where('partner_account_id', $partner->id)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['branch_id' => ['الفرع غير موجود.']]);
        }
        foreach ($data as $key => $value) {
            $value = is_string($value) ? (trim($value) ?: null) : $value;
            if ($family->{$key} != $value) {
                $changes[$key] = [$family->{$key}, $value];
                $family->{$key} = $value;
            }
        }
        if ($changes) {
            $family->save();
            $this->families->audit($partner, $family, 'family', $family->id, 'family_updated', $changes, null, $request->ip());
        }

        return $this->me($request);
    }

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
            'consent.accepted' => 'الموافقة على حفظ بياناتك مطلوبة.',
            'min' => 'القيمة قصيرة.',
            'max' => 'القيمة طويلة.',
            'invite.*' => 'رابط الدعوة غير صالح.',
        ]);
        $invite = $this->families->resolveInvite($data['invite']);
        $family = $this->families->register($invite, $data, $request->ip());

        return $this->session($request, $family, 'تم تسجيلك. '.\App\Services\Partners\PartnerFamilyService::displayName($family->partner_account_id).' يراجع طلبك ويفعّله.', 201);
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
            return response()->json(['message' => 'رقمك مسجّل عند أكثر من متجر. اختر المتجر.', 'choose' => $result], 409);
        }

        return $this->session($request, $result, 'أهلاً فيك.');
    }

    public function me(Request $request): JsonResponse
    {
        $family = $this->family($request);

        $partner = PartnerAccount::query()->with('family')->findOrFail($family->partner_account_id);
        $template = $this->agency->published($partner);

        return response()->json(['data' => $this->families->payload($family, false) + [
            'partner' => $this->families->brand($partner) + ['phone' => $partner->family?->phone],
            'branches' => PartnerBranch::query()->where('partner_account_id', $partner->id)->where('is_active', true)
                ->orderBy('name')->get(['id', 'name', 'city', 'phone']),
            'contract_needs_signature' => $template !== null && $family->status === 'active'
                && ! \App\Models\PartnerAgencySignature::query()->where('partner_family_id', $family->id)
                    ->where('partner_agency_template_id', $template->id)->exists(),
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
