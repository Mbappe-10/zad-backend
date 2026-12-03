<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\PartnerAccount;
use App\Models\PartnerBranch;
use App\Models\PartnerFamily;
use App\Models\PartnerFamilyAudit;
use App\Services\Partners\PartnerAccountService;
use App\Services\Partners\PartnerFamilyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Partner dashboard: its productive families, invite link, branches and brand («هويتي»).
 * Owner only, and every row is filtered by the signed-in partner's id.
 */
class PartnerFamiliesController extends Controller
{
    public function __construct(
        private readonly PartnerAccountService $partners,
        private readonly PartnerFamilyService $families,
        private readonly \App\Services\Partners\PartnerAgencyService $agency,
    ) {}

    /* ---------------------------------------------------------------- agency contracts (عقود الوكالة) */

    public function agency(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $published = $this->agency->published($partner);
        $signed = $published ? \App\Models\PartnerAgencySignature::query()->where('partner_agency_template_id', $published->id)
            ->where('status', 'signed')->count() : 0;

        return response()->json(['data' => [
            'draft' => $this->agency->templatePayload($this->agency->draft($partner->loadMissing('family'))),
            'published' => $this->agency->templatePayload($published),
            'placeholders' => ['{partner_name}', '{partner_unified_number}', '{partner_representative}', '{partner_representative_title}',
                '{family_owner_name}', '{family_store_name}', '{family_national_id}', '{family_fl_number}'],
            'stats' => [
                'active_families' => PartnerFamily::query()->where('partner_account_id', $partner->id)->where('status', 'active')->count(),
                'signed_current' => $signed,
            ],
        ]]);
    }

    public function saveAgency(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $data = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:160'],
            'body' => ['required', 'string', 'min:50', 'max:30000'],
            'partner_party' => ['required', 'array'],
            'partner_party.legal_name' => ['required', 'string', 'max:160'],
            'partner_party.unified_number' => ['nullable', 'string', 'max:20'],
            'partner_party.representative_name' => ['nullable', 'string', 'max:80'],
            'partner_party.representative_title' => ['nullable', 'string', 'max:80'],
            'partner_party.address' => ['nullable', 'string', 'max:200'],
            'partner_party.phone' => ['nullable', 'string', 'max:20'],
            'stamp' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:400'],
            'remove_stamp' => ['sometimes', 'boolean'],
            'logo' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:400'],
            'remove_logo' => ['sometimes', 'boolean'],
        ], $this->messages() + [
            'body.min' => 'نص العقد قصير.',
            'partner_party.legal_name.required' => 'اكتب اسم المنشأة.',
            'stamp.mimes' => 'الختم لازم يكون صورة PNG أو JPG أو WEBP.',
            'stamp.max' => 'حجم الختم لازم يكون أقل من 400 كيلوبايت.',
            'logo.mimes' => 'الشعار لازم يكون صورة PNG أو JPG أو WEBP.',
            'logo.max' => 'حجم الشعار لازم يكون أقل من 400 كيلوبايت.',
        ]);
        $draft = $this->agency->draft($partner->loadMissing('family'));
        $update = ['title' => trim($data['title']), 'body' => trim($data['body']), 'partner_party' => $data['partner_party']];
        foreach (['stamp', 'logo'] as $key) {
            if ($request->hasFile($key)) {
                $file = $request->file($key);
                $mime = $file->getMimeType();
                abort_unless(in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true) && @getimagesize($file->getRealPath()), 422, 'الملف مو صورة صالحة.');
                $update[$key] = 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($file->getRealPath()));
            } elseif ($request->boolean('remove_'.$key)) {
                $update[$key] = null;
            }
        }
        $draft->update($update);
        $this->families->audit($partner, null, 'partner', $request->user()->id, 'agency_draft_saved', ['version' => [null, $draft->version]], null, $request->ip());

        return response()->json(['data' => $this->agency->templatePayload($draft->fresh()), 'message' => 'تم حفظ المسودة.']);
    }

    public function publishAgency(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $t = $this->agency->publish($partner);
        $this->families->audit($partner, null, 'partner', $request->user()->id, 'agency_published', ['version' => [null, $t->version]], null, $request->ip());

        return response()->json(['data' => $this->agency->templatePayload($t), 'message' => 'تم نشر العقد. الأسر الفعّالة توقّعه من بوابتها.']);
    }

    public function agencySignatures(Request $request): JsonResponse
    {
        $partner = $this->partner($request);

        return response()->json(['data' => \App\Models\PartnerAgencySignature::query()->where('partner_account_id', $partner->id)
            ->latest('id')->limit(500)->get()->map(fn ($s) => $this->agency->signaturePayload($s))]);
    }

    public function agencySignature(Request $request, int $signature): JsonResponse
    {
        $partner = $this->partner($request);
        $row = \App\Models\PartnerAgencySignature::query()->whereKey($signature)->where('partner_account_id', $partner->id)->firstOrFail();

        return response()->json(['data' => $this->agency->signaturePayload($row, true)]);
    }

    public function revokeAgency(Request $request, int $signature): JsonResponse
    {
        $partner = $this->partner($request);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']], ['reason.required' => 'اكتب سبب الإلغاء.']);
        $row = $this->agency->revoke($partner, $signature, $data['reason']);
        $this->families->audit($partner, PartnerFamily::query()->find($row->partner_family_id), 'partner', $request->user()->id,
            'agency_revoked', ['contract' => [$row->contract_number, null]], $data['reason'], $request->ip());

        return response()->json(['data' => $this->agency->signaturePayload($row)]);
    }

    public function overview(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $counts = PartnerFamily::query()->where('partner_account_id', $partner->id)
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return response()->json(['data' => [
            'families' => [
                'total' => (int) $counts->sum(),
                'pending' => (int) ($counts['pending'] ?? 0),
                'active' => (int) ($counts['active'] ?? 0),
                'suspended' => (int) ($counts['suspended'] ?? 0),
            ],
            'branches' => PartnerBranch::query()->where('partner_account_id', $partner->id)->where('is_active', true)->count(),
            'brand' => $this->families->brand($partner),
            'can_invite' => $this->families->partnerOpen($partner),
        ]]);
    }

    /* ---------------------------------------------------------------- families */

    public function index(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $data = $request->validate([
            'status' => ['nullable', 'in:pending,active,suspended,rejected'],
            'q' => ['nullable', 'string', 'max:60'],
            'branch_id' => ['nullable', 'integer'],
        ]);
        $rows = PartnerFamily::query()->where('partner_account_id', $partner->id)
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['branch_id'] ?? null, fn ($q, $b) => $q->where('partner_branch_id', $b))
            ->when($data['q'] ?? null, function ($q, $term) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';
                $q->where(fn ($w) => $w->where('owner_name', 'like', $like)->orWhere('store_name', 'like', $like)->orWhere('phone', 'like', $like));
            })
            ->orderByRaw("case when status = 'pending' then 0 else 1 end")->latest('id')->limit(300)->get();

        return response()->json(['data' => $rows->map(fn ($f) => $this->families->payload($f))->values()]);
    }

    public function update(Request $request, int $family): JsonResponse
    {
        $partner = $this->partner($request);
        $row = $this->own($partner, $family);
        $data = $request->validate([
            'owner_name' => ['sometimes', 'string', 'min:2', 'max:80'],
            'store_name' => ['sometimes', 'string', 'min:2', 'max:80'],
            'city' => ['sometimes', 'nullable', 'string', 'max:60'],
            'fl_number' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9\-]+$/'],
            'partner_branch_id' => ['sometimes', 'nullable', 'integer'],
            'vat_number' => ['sometimes', 'nullable', 'regex:/^3[0-9]{13}3$/'],
        ], $this->messages() + ['vat_number.regex' => 'الرقم الضريبي 15 رقم يبدأ وينتهي بـ 3.']);

        return response()->json(['data' => $this->families->payload(
            $this->families->update($partner, $row, $data, $request->user()->id, $request->ip())
        )]);
    }

    public function action(Request $request, int $family, string $action): JsonResponse
    {
        $partner = $this->partner($request);
        $row = $this->own($partner, $family);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);

        return response()->json(['data' => $this->families->payload(
            $this->families->decide($partner, $row, $action, $data['reason'] ?? null, $request->user()->id, $request->ip())
        )]);
    }

    public function resetPin(Request $request, int $family): JsonResponse
    {
        $partner = $this->partner($request);
        $pin = $this->families->resetPin($partner, $this->own($partner, $family), $request->user()->id, $request->ip());

        return response()->json(['data' => ['pin' => $pin], 'message' => 'هذا الرمز الجديد. أرسله للأسرة، وما يظهر مرة ثانية.']);
    }

    public function history(Request $request, int $family): JsonResponse
    {
        $partner = $this->partner($request);
        $row = $this->own($partner, $family);

        return response()->json(['data' => PartnerFamilyAudit::query()->where('partner_account_id', $partner->id)
            ->where('partner_family_id', $row->id)->latest('id')->limit(100)->get()
            ->map(fn ($a) => [
                'action' => $a->action, 'actor' => $a->actor, 'changes' => $a->changes,
                'reason' => $a->reason, 'at' => $a->created_at?->toIso8601String(),
            ])]);
    }

    /* ---------------------------------------------------------------- invite link */

    public function invite(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        abort_unless($this->families->partnerOpen($partner), 409, 'رابط الدعوة يشتغل بعد توقيع العقد وتفعيل الاشتراك.');
        [$invite, $token] = $this->families->invite($partner);

        return response()->json(['data' => $this->invitePayload($invite, $token)]);
    }

    public function rotateInvite(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        abort_unless($this->families->partnerOpen($partner), 409, 'رابط الدعوة يشتغل بعد توقيع العقد وتفعيل الاشتراك.');
        [$invite, $token] = $this->families->rotateInvite($partner, $request->ip());

        return response()->json(['data' => $this->invitePayload($invite, $token), 'message' => 'تم إنشاء رابط جديد، والرابط القديم توقف.']);
    }

    private function invitePayload($invite, string $token): array
    {
        $base = rtrim((string) config('zad_runtime.public_web_url', 'https://zad-sync-sa.onrender.com'), '/');

        return [
            'token' => $token,
            'url' => $base.'/?partner_invite='.$token,
            'joins_count' => (int) $invite->joins_count,
            'created_at' => $invite->created_at?->toIso8601String(),
        ];
    }

    /* ---------------------------------------------------------------- branches */

    public function branches(Request $request): JsonResponse
    {
        $partner = $this->partner($request);

        return response()->json(['data' => PartnerBranch::query()->where('partner_account_id', $partner->id)
            ->orderByDesc('is_active')->orderBy('name')->get()
            ->map(fn (PartnerBranch $b) => $this->branchPayload($b))]);
    }

    public function storeBranch(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        abort_if(PartnerBranch::query()->where('partner_account_id', $partner->id)->count() >= 50, 422, 'وصلت للحد الأعلى من الفروع.');
        $data = $this->branchInput($request, $partner, null);
        $branch = PartnerBranch::query()->create($data + ['partner_account_id' => $partner->id, 'is_active' => true]);
        $this->families->audit($partner, null, 'partner', $request->user()->id, 'branch_created', ['name' => [null, $branch->name]], null, $request->ip());

        return response()->json(['data' => $this->branchPayload($branch)], 201);
    }

    public function updateBranch(Request $request, int $branch): JsonResponse
    {
        $partner = $this->partner($request);
        $row = PartnerBranch::query()->whereKey($branch)->where('partner_account_id', $partner->id)->firstOrFail();
        $data = $this->branchInput($request, $partner, $row->id, true);
        $before = $row->only(array_keys($data));
        $row->update($data);
        $this->families->audit($partner, null, 'partner', $request->user()->id, 'branch_updated',
            ['before' => $before, 'after' => $row->only(array_keys($data))], null, $request->ip());

        return response()->json(['data' => $this->branchPayload($row)]);
    }

    private function branchInput(Request $request, PartnerAccount $partner, ?int $ignore, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        $data = $request->validate([
            'name' => [$req, 'string', 'min:2', 'max:80'],
            'city' => ['sometimes', 'nullable', 'string', 'max:60'],
            'address' => ['sometimes', 'nullable', 'string', 'max:200'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^[0-9+ ]+$/'],
            'is_active' => ['sometimes', 'boolean'],
        ], $this->messages());
        if (isset($data['name']) && PartnerBranch::query()->where('partner_account_id', $partner->id)
            ->where('name', trim($data['name']))->when($ignore, fn ($q) => $q->whereKeyNot($ignore))->exists()) {
            abort(422, 'عندك فرع بنفس الاسم.');
        }

        return array_map(fn ($v) => is_string($v) ? trim($v) : $v, $data);
    }

    private function branchPayload(PartnerBranch $b): array
    {
        return [
            'id' => $b->id, 'name' => $b->name, 'city' => $b->city, 'address' => $b->address,
            'phone' => $b->phone, 'is_active' => (bool) $b->is_active,
            'families_count' => PartnerFamily::query()->where('partner_branch_id', $b->id)->count(),
        ];
    }

    /* ---------------------------------------------------------------- brand («هويتي») */

    public function updateBrand(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $data = $request->validate([
            'brand_name' => ['sometimes', 'nullable', 'string', 'max:80'],
            'brand_tagline' => ['sometimes', 'nullable', 'string', 'max:160'],
            'brand_color' => ['sometimes', 'nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'logo' => ['sometimes', 'nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:400'],
            'remove_logo' => ['sometimes', 'boolean'],
        ], $this->messages() + [
            'brand_color.regex' => 'اللون لازم يكون بصيغة مثل #F26A21.',
            'logo.mimes' => 'الشعار لازم يكون صورة PNG أو JPG أو WEBP.',
            'logo.max' => 'حجم الشعار لازم يكون أقل من 400 كيلوبايت.',
        ]);
        $update = collect($data)->only(['brand_name', 'brand_tagline', 'brand_color'])
            ->map(fn ($v) => is_string($v) ? (trim($v) ?: null) : $v)->all();
        if ($request->hasFile('logo')) {
            $file = $request->file('logo');
            $mime = $file->getMimeType();
            abort_unless(in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true) && @getimagesize($file->getRealPath()),
                422, 'الملف مو صورة صالحة.');
            $update['brand_logo'] = 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($file->getRealPath()));
        } elseif ($request->boolean('remove_logo')) {
            $update['brand_logo'] = null;
        }
        $before = $partner->only(['brand_name', 'brand_tagline', 'brand_color']);
        $partner->update($update);
        $this->families->audit($partner, null, 'partner', $request->user()->id, 'brand_updated',
            ['before' => $before, 'after' => $partner->only(['brand_name', 'brand_tagline', 'brand_color']),
                'logo_changed' => array_key_exists('brand_logo', $update)], null, $request->ip());

        return response()->json(['data' => $this->families->brand($partner->fresh()), 'message' => 'تم حفظ هويتك.']);
    }

    /* ---------------------------------------------------------------- helpers */

    private function partner(Request $request): PartnerAccount
    {
        $partner = $this->partners->forUser($request->user());
        abort_unless($partner !== null, 403, 'هذه الصفحة لحسابات الشركاء فقط.');
        abort_if($partner->status === 'suspended', 403, 'حساب الشريك موقوف من إدارة زاد سينك.');

        return $partner;
    }

    /** 404 for another partner's family: its existence is never confirmed. */
    private function own(PartnerAccount $partner, int $id): PartnerFamily
    {
        return PartnerFamily::query()->whereKey($id)->where('partner_account_id', $partner->id)->firstOrFail();
    }

    private function messages(): array
    {
        return [
            'required' => 'هذا الحقل مطلوب.',
            'min' => 'القيمة قصيرة.',
            'max' => 'القيمة طويلة.',
            'string' => 'القيمة غير صحيحة.',
            'integer' => 'القيمة غير صحيحة.',
            'regex' => 'الصيغة غير صحيحة.',
            'boolean' => 'القيمة غير صحيحة.',
        ];
    }
}
