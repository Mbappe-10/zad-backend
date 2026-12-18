<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\AppProfile;
use App\Models\CustomRequest;
use App\Models\CustomRequestStore;
use App\Models\Store;
use App\Services\App\CustomRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** «على كيفك» for the family: requests it was invited to, price cards, chat and its settings. */
class FamilyCustomRequestController extends Controller
{
    public function __construct(private readonly CustomRequestService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $store = $this->store($request);
        $ids = CustomRequestStore::query()->where('store_id', $store->id)->latest('id')->limit(60)->pluck('custom_request_id');
        $items = CustomRequest::query()->whereIn('id', $ids)->latest('id')->get()
            ->map(fn (CustomRequest $r) => $this->service->familyPayload($r, $store))->values();

        return response()->json(['data' => $items, 'settings' => $this->service->storeSettings($store)]);
    }

    public function show(Request $request, CustomRequest $customRequest): JsonResponse
    {
        $store = $this->store($request);
        $participant = $this->service->participant($customRequest, $store->id);
        $participant->forceFill(['family_read_at' => now()])->save();

        return response()->json([
            'data' => $this->service->familyPayload($customRequest, $store),
            'messages' => $this->service->messagesPayload($customRequest, $store->id),
        ]);
    }

    public function offer(Request $request, CustomRequest $customRequest): JsonResponse
    {
        $store = $this->store($request);
        $data = $request->validate([
            'price' => ['required', 'numeric', 'min:1', 'max:100000'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        $this->service->offer($customRequest, $store, (float) $data['price'], $data['note'] ?? null, $request->user()->id);

        return $this->show($request, $customRequest->fresh());
    }

    public function decline(Request $request, CustomRequest $customRequest): JsonResponse
    {
        $store = $this->store($request);
        $data = $request->validate(['reason' => ['required', 'string', 'max:300']], ['reason.required' => 'اختر سبب الاعتذار.']);
        $this->service->decline($customRequest, $store, $data['reason']);

        return $this->show($request, $customRequest->fresh());
    }

    public function send(Request $request, CustomRequest $customRequest): JsonResponse
    {
        $store = $this->store($request);
        $data = $request->validate([
            'body' => ['nullable', 'string', 'max:500'],
            'voice' => ['nullable', 'file', 'max:2048'],
            'voice_seconds' => ['nullable', 'integer', 'min:1', 'max:120'],
        ]);
        $this->service->message($customRequest, $store->id, 'family', $data['body'] ?? null, $request->file('voice'), $data['voice_seconds'] ?? null, $request->user()->id);

        return $this->show($request, $customRequest->fresh());
    }

    public function settings(Request $request): JsonResponse
    {
        $store = $this->store($request);
        if ($request->isMethod('patch')) {
            $data = $request->validate([
                'enabled' => ['sometimes', 'boolean'],
                'open_requests' => ['sometimes', 'boolean'],
                'min_amount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000'],
                'min_notice_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:20160'],
                'daily_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:200'],
            ]);

            return response()->json(['data' => $this->service->saveStoreSettings($store, $data)]);
        }

        return response()->json(['data' => $this->service->storeSettings($store)]);
    }

    private function store(Request $request): Store
    {
        $profile = AppProfile::query()->where('user_id', $request->user()->id)->first();
        abort_unless($profile?->productive_family_id !== null, 403, 'هذا الحساب غير مرتبط بأسرة منتجة.');
        $store = Store::query()->where('productive_family_id', $profile->productive_family_id)->first();
        abort_unless($store !== null, 404, 'ما فيه متجر لهذي الأسرة.');

        return $store;
    }
}
