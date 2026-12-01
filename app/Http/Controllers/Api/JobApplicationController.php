<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\JobApplication;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class JobApplicationController extends Controller
{
    /** Public: the «انضم إلينا» form on the company profile. */
    public function store(Request $request): JsonResponse
    {
        // Bots fill every field; people never see this one.
        if (filled($request->input('website'))) {
            return response()->json(['message' => 'تم استلام طلبك.'], 201);
        }

        // Usernames are kept without the @ and without links.
        foreach (['tiktok', 'snapchat', 'instagram'] as $network) {
            $value = trim((string) $request->input($network));
            $value = preg_replace('~^(https?://)?(www\.)?(tiktok\.com/@|snapchat\.com/add/|instagram\.com/)~i', '', $value);
            $request->merge([$network => $value === '' ? null : ltrim(rtrim((string) $value, '/'), '@')]);
        }

        $handle = ['nullable', 'string', 'regex:/^[A-Za-z0-9._-]{2,30}$/'];
        $data = $request->validate([
            'kind' => ['required', Rule::in(JobApplication::KINDS)],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'phone' => ['required', 'string', 'regex:/^\+?[0-9\s-]{8,20}$/'],
            'email' => ['required', 'email:rfc', 'max:160'],
            'area' => ['nullable', 'required_if:kind,job,partnership', Rule::in(JobApplication::AREAS)],
            'area_other' => ['nullable', 'required_if:area,أخرى', 'string', 'max:120'],
            'city' => ['nullable', 'string', 'max:80'],
            // A content creator gives at least one of the three usernames.
            'tiktok' => [...$handle, Rule::requiredIf(fn (): bool => $request->input('kind') === 'influencer'
                && blank($request->input('snapchat')) && blank($request->input('instagram')))],
            'snapchat' => $handle,
            'instagram' => $handle,
            'company' => ['nullable', 'required_if:kind,agency', 'string', 'max:120'],
            'message' => ['nullable', 'string', 'max:2000'],
        ], [
            'tiktok.required' => 'اكتب يوزر واحد على الأقل (تيك توك أو سناب أو إنستقرام).',
            'tiktok.regex' => 'اكتب اليوزر بس، بدون رابط.',
            'snapchat.regex' => 'اكتب اليوزر بس، بدون رابط.',
            'instagram.regex' => 'اكتب اليوزر بس، بدون رابط.',
            'company.required_if' => 'اكتب اسم الشركة.',
            'area.required_if' => 'اختر المجال.',
        ]);

        $data['phone'] = preg_replace('/[\s-]+/', '', $data['phone']);
        // Keep only what belongs to the chosen kind.
        if ($data['kind'] !== 'influencer') {
            $data['tiktok'] = $data['snapchat'] = $data['instagram'] = null;
        }
        if ($data['kind'] !== 'agency') {
            $data['company'] = null;
        }
        if (! in_array($data['kind'], ['job', 'partnership'], true)) {
            $data['area'] = $data['area_other'] = null;
        }
        $data['ip_hash'] = hash('sha256', (string) $request->ip().'|'.config('app.key'));

        // One open application per phone: a resend updates it instead of piling up.
        JobApplication::query()->updateOrCreate(
            ['phone' => $data['phone'], 'kind' => $data['kind'], 'status' => 'new'],
            $data,
        );

        return response()->json(['message' => 'تم استلام طلبك، وبيتواصل معك فريق زاد سينك.'], 201);
    }

    /** Dashboard: HR → المتقدمين. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['nullable', Rule::in(JobApplication::KINDS)],
            'area' => ['nullable', Rule::in(JobApplication::AREAS)],
            'status' => ['nullable', Rule::in(JobApplication::STATUSES)],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $query = JobApplication::query()
            ->when($data['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))
            ->when($data['area'] ?? null, fn ($q, $v) => $q->where('area', $v))
            ->when($data['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($data['search'] ?? null, function ($q, $v): void {
                $like = '%'.addcslashes($v, '%_\\').'%';
                $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('phone', 'like', $like)->orWhere('email', 'like', $like)->orWhere('tiktok', 'like', $like)->orWhere('snapchat', 'like', $like)->orWhere('instagram', 'like', $like)->orWhere('company', 'like', $like));
            })
            ->latest('id');

        $counts = JobApplication::query()->selectRaw('kind, COUNT(*) AS total')->groupBy('kind')->pluck('total', 'kind');

        return response()->json([
            'data' => $query->paginate((int) ($data['per_page'] ?? 20)),
            'counts' => [
                'all' => (int) $counts->sum(),
                'new' => JobApplication::query()->where('status', 'new')->count(),
                'by_kind' => $counts,
            ],
        ]);
    }

    public function update(Request $request, JobApplication $application): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(JobApplication::STATUSES)]]);
        $application->update($data);

        return response()->json(['data' => $application->fresh()]);
    }
}
