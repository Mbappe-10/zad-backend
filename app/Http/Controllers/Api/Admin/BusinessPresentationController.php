<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\BusinessPresentation;
use App\Services\Presentations\BusinessPresentationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** «العروض التجارية»: platform owner only, checked here on every action (not only hidden in the UI). */
class BusinessPresentationController extends Controller
{
    public function __construct(private readonly BusinessPresentationService $presentations)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->ensureOwner($request);

        $q = BusinessPresentation::query()->latest('id');
        if ($search = trim((string) $request->query('search'))) {
            $q->where(fn ($w) => $w->where('recipient_name', 'like', "%{$search}%")->orWhere('organization', 'like', "%{$search}%"));
        }
        if ($purpose = $request->query('purpose')) {
            $q->where('purpose', $purpose);
        }
        if ($status = $request->query('status')) {
            match ($status) {
                'revoked' => $q->whereNotNull('revoked_at'),
                'expired' => $q->whereNull('revoked_at')->where('expires_at', '<=', now()),
                'active' => $q->whereNull('revoked_at')->where('expires_at', '>', now()),
                default => null,
            };
        }

        return response()->json([
            'data' => $q->limit(300)->get()->map(fn ($p) => $this->presentations->payload($p))->values(),
            'purposes' => collect(BusinessPresentationService::PURPOSES)->map(fn ($v, $k) => ['key' => $k] + $v)->values(),
            'profile_url' => $this->presentations->profileUrl(),
        ]);
    }

    public function preview(Request $request, string $deck): JsonResponse
    {
        $this->ensureOwner($request);

        return response()->json(['html' => $this->presentations->html($deck)])
            ->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): JsonResponse
    {
        $this->ensureOwner($request);

        $data = $request->validate([
            'purpose' => ['required', Rule::in(array_keys(BusinessPresentationService::PURPOSES))],
            'recipient_name' => ['required', 'string', 'max:160'],
            'organization' => ['nullable', 'string', 'max:160'],
            'recipient_phone' => ['nullable', 'string', 'max:24', 'regex:/^[0-9+\s-]*$/'],
            'device_limit' => ['nullable', 'integer', Rule::in([0, 1, 2, 3])],
            'internal_note' => ['nullable', 'string', 'max:2000'],
            'expires_in' => ['nullable', Rule::in(['24h', '7d', '30d', 'custom'])],
            'expires_at' => ['required_if:expires_in,custom', 'nullable', 'date', 'after:now', 'before:+1 year'],
        ]);

        [$presentation] = $this->presentations->create($data, $request->user()?->id);

        return response()->json(['data' => $this->presentations->payload($presentation)], 201);
    }

    public function revoke(Request $request, BusinessPresentation $presentation): JsonResponse
    {
        $this->ensureOwner($request);

        if (! $presentation->revoked_at) {
            $presentation->forceFill(['revoked_at' => now()])->save();
        }

        return response()->json(['data' => $this->presentations->payload($presentation->fresh())]);
    }

    private function ensureOwner(Request $request): void
    {
        $user = $request->user();
        $owner = $user && (
            (bool) $user->getAttribute('is_platform_owner') === true
            || $user->getAttribute('role') === 'platform_owner'
            || (method_exists($user, 'hasRole') && $user->hasRole('platform_owner'))
        );

        abort_unless($owner, 403, 'هذه الصفحة خاصة بمالك المنصة.');
    }

    public function views(Request $request, BusinessPresentation $presentation): JsonResponse
    {
        $this->ensureOwner($request);

        return response()->json(['data' => [
            'link' => $this->presentations->payload($presentation),
            'views' => $this->presentations->views($presentation),
        ]]);
    }

    public function resetDevices(Request $request, BusinessPresentation $presentation): JsonResponse
    {
        $this->ensureOwner($request);
        $this->presentations->resetDevices($presentation);

        return response()->json(['data' => $this->presentations->payload($presentation->fresh())]);
    }
}
