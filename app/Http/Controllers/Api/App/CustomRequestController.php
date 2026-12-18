<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\AppGuestSession;
use App\Models\CustomRequest;
use App\Services\App\CustomRequestService;
use App\Services\App\GuestSessionAuthenticator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** «على كيفك» for the customer: always tied to the signed guest session, like checkout. */
class CustomRequestController extends Controller
{
    public function __construct(
        private readonly CustomRequestService $service,
        private readonly GuestSessionAuthenticator $guests,
    ) {
    }

    public function config(): JsonResponse
    {
        $s = $this->service->settings();

        return response()->json(['data' => [
            'enabled' => (bool) $s['enabled'],
            'min_lead_minutes' => (int) $s['min_lead_minutes'],
            'max_days_ahead' => (int) $s['max_days_ahead'],
            'min_budget' => (float) $s['min_budget'],
            'voice_max_seconds' => (int) $s['voice_max_seconds'],
            'max_families' => (int) $s['max_families'],
        ]]);
    }

    public function index(Request $request): JsonResponse
    {
        $guest = $this->guest($request);
        $items = CustomRequest::query()->where('guest_session_id', $guest->id)->latest('id')->limit(30)->get()
            ->map(fn (CustomRequest $r) => $this->service->customerPayload($r))->values();

        return response()->json(['data' => $items]);
    }

    public function store(Request $request): JsonResponse
    {
        $guest = $this->guest($request);
        $voiceMax = (int) $this->service->settings()['voice_max_seconds'];
        $data = $request->validate([
            'description' => ['required_without:voice', 'nullable', 'string', 'max:1000'],
            'voice' => ['nullable', 'file', 'max:2048', 'mimetypes:audio/webm,audio/ogg,audio/mpeg,audio/mp4,audio/x-m4a,audio/aac,audio/wav,audio/x-wav,video/webm,video/mp4,application/octet-stream'],
            'voice_seconds' => ['nullable', 'integer', 'min:1', 'max:'.$voiceMax],
            'image' => ['nullable', 'file', 'image', 'max:6144'],
            'delivery_at' => ['required', 'date'],
            'budget_min' => ['required', 'numeric', 'min:1', 'max:100000'],
            'budget_max' => ['required', 'numeric', 'min:1', 'max:100000'],
            'contact_phone' => ['required', 'string', 'regex:/^05[0-9]{8}$/D'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'address' => ['nullable', 'array'],
            'city_id' => ['nullable', 'integer', 'exists:cities,id'],
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
        ], [
            'description.required_without' => 'اكتب أو سجّل وش خاطرك تاكل.',
            'contact_phone.regex' => 'اكتب رقم جوال سعودي يبدأ بـ 05.',
        ]);
        $data['description'] = trim((string) ($data['description'] ?? '')) ?: '🎙 طلب برسالة صوتية';

        $created = $this->service->create($guest->id, $request->user()?->id, $data, $request->file('voice'), $request->file('image'));

        return response()->json(['message' => 'وصل طلبك للأسر.', 'data' => $this->service->customerPayload($created)], 201);
    }

    public function show(Request $request, CustomRequest $customRequest): JsonResponse
    {
        $this->owns($request, $customRequest);

        return response()->json(['data' => $this->service->customerPayload($customRequest)]);
    }

    public function messages(Request $request, CustomRequest $customRequest, int $store): JsonResponse
    {
        $this->owns($request, $customRequest);
        $participant = $this->service->participant($customRequest, $store);
        $participant->forceFill(['customer_read_at' => now()])->save();

        return response()->json(['data' => $this->service->messagesPayload($customRequest, $store),
            'thread' => $this->service->customerPayload($customRequest->fresh())['threads']]);
    }

    public function send(Request $request, CustomRequest $customRequest, int $store): JsonResponse
    {
        $this->owns($request, $customRequest);
        $data = $request->validate([
            'body' => ['nullable', 'string', 'max:500'],
            'voice' => ['nullable', 'file', 'max:2048'],
            'voice_seconds' => ['nullable', 'integer', 'min:1', 'max:120'],
        ]);
        $this->service->message($customRequest, $store, 'customer', $data['body'] ?? null, $request->file('voice'), $data['voice_seconds'] ?? null, $request->user()?->id);

        return response()->json(['data' => $this->service->messagesPayload($customRequest, $store)], 201);
    }

    public function counter(Request $request, CustomRequest $customRequest, int $store): JsonResponse
    {
        $this->owns($request, $customRequest);
        $data = $request->validate(['amount' => ['required', 'numeric', 'min:1', 'max:100000']]);
        $this->service->counter($customRequest, $store, (float) $data['amount']);

        return response()->json(['data' => $this->service->messagesPayload($customRequest, $store)], 201);
    }

    /** Accepts a price card by its id; returns the unpaid order for the usual payment page. */
    public function accept(Request $request, CustomRequest $customRequest, int $offer): JsonResponse
    {
        $this->owns($request, $customRequest);
        $order = $this->service->accept($customRequest, $offer);

        return response()->json([
            'message' => 'السعر صار مقفول. ادفع عشان تبدأ الأسرة.',
            'data' => $order->loadMissing(['items', 'store', 'schedule']),
            'amount_due' => (float) $order->total,
            'request' => $this->service->customerPayload($customRequest->fresh()),
        ]);
    }

    public function cancel(Request $request, CustomRequest $customRequest): JsonResponse
    {
        $this->owns($request, $customRequest);

        return response()->json(['data' => $this->service->customerPayload($this->service->cancelByCustomer($customRequest))]);
    }

    private function guest(Request $request): AppGuestSession
    {
        $guestId = trim((string) $request->header('X-Guest-Session', ''));
        abort_if($guestId === '', 401, 'افتح التطبيق من جديد ثم حاول مرة ثانية.');
        $deviceId = $request->input('device_id', $request->header('X-Device-Id'));

        return $this->guests->authenticate($guestId, $this->guests->tokenFromRequest($request), is_string($deviceId) ? $deviceId : null);
    }

    private function owns(Request $request, CustomRequest $customRequest): void
    {
        abort_unless($this->guest($request)->id === $customRequest->guest_session_id, 404);
    }
}
