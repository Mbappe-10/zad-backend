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

        $data = $request->validate([
            'kind' => ['required', Rule::in(JobApplication::KINDS)],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'phone' => ['required', 'string', 'regex:/^\+?[0-9\s-]{8,20}$/'],
            'email' => ['required', 'email:rfc', 'max:160'],
            'area' => ['required', Rule::in(JobApplication::AREAS)],
            'area_other' => ['nullable', 'required_if:area,أخرى', 'string', 'max:120'],
            'city' => ['nullable', 'string', 'max:80'],
            'message' => ['nullable', 'string', 'max:2000'],
        ]);

        $data['phone'] = preg_replace('/[\s-]+/', '', $data['phone']);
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
                $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('phone', 'like', $like)->orWhere('email', 'like', $like));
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
