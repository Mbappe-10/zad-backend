<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\Marketer;
use App\Models\MarketerSetting;
use App\Models\PlatformRecord;
use App\Models\RolePortalRecord;
use App\Services\Marketers\MarketerContentService;
use App\Services\Marketers\MarketerCouponService;
use App\Services\Marketers\MarketerLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** «المسوّق بالعمولة» in the app: registration, one coupon, what it earned, and today's share. */
final class MarketerController extends Controller
{
    public function __construct(private readonly MarketerCouponService $coupons, private readonly MarketerLedger $ledger) {}

    /** Public: whether «حسابي» shows the button, and the main numbers. */
    public function offer(): JsonResponse
    {
        $s = MarketerSetting::current();

        return response()->json(['data' => ['open' => $s->enabled && $s->registration_open && self::contract() !== null,
            'running' => $s->enabled, 'terms' => $s->terms()]]);
    }

    public function me(Request $request, MarketerContentService $content): JsonResponse
    {
        $marketer = Marketer::query()->where('user_id', $request->user()->id)->first();
        if ($marketer === null) {
            return response()->json(['data' => ['step' => 'profile', 'name' => $request->user()->displayName('ar')]]);
        }
        $marketer->update(['last_seen_at' => now(), 'unanswered' => 0]);

        return response()->json(['data' => $this->payload($marketer, $content)]);
    }

    public function register(Request $request, MarketerContentService $content): JsonResponse
    {
        $data = $this->profile($request, true);
        $user = $request->user();
        abort_if((bool) $user->is_platform_owner || (method_exists($user, 'getRoleNames') && $user->getRoleNames()->isNotEmpty()), 409,
            'هذا حساب إدارة. سجّل بإيميل قوقل ثاني.');
        $existing = Marketer::query()->where('user_id', $user->id)->first();
        if ($existing === null) {
            $s = MarketerSetting::current();
            abort_unless($s->enabled && $s->registration_open && self::contract() !== null, 403, 'التسجيل مقفل حالياً.');
            // The same person on a second Google account is still one marketer with one coupon.
            if (Marketer::query()->where('phone', $data['phone'])->exists()) {
                throw ValidationException::withMessages(['phone' => ['هذا الرقم مسجّل عند مسوّق ثاني. لو هو رقمك، كلم الدعم.']]);
            }
            $existing = Marketer::query()->create([...$data, 'user_id' => $user->id, 'last_seen_at' => now()])->refresh();
        }

        return response()->json(['message' => 'أهلاً فيك. باقي العقد.', 'data' => $this->payload($existing, $content)], 201);
    }

    public function update(Request $request, MarketerContentService $content): JsonResponse
    {
        $marketer = $this->marketer($request);
        $data = $request->validate([
            'nickname' => ['sometimes', 'string', 'min:2', 'max:40'],
            'message_frequency' => ['sometimes', Rule::in(['daily', 'every3', 'off'])],
            'coupon_on' => ['sometimes', 'boolean'],
        ]);
        abort_if($marketer->status !== 'active' && $request->has('coupon_on'), 403, 'حسابك موقوف. كلم الدعم.');
        $marketer->update($data);
        if (array_key_exists('coupon_on', $data)) {
            $this->coupons->sync($marketer);
        }

        return response()->json(['message' => 'انحفظ.', 'data' => $this->payload($marketer->refresh(), $content)]);
    }

    public function check(Request $request): JsonResponse
    {
        $code = $request->validate(['code' => ['required', 'string', 'max:40']])['code'];
        $this->marketer($request);
        $why = $this->coupons->problem($code);

        return response()->json(['data' => ['code' => $this->coupons->clean($code), 'free' => $why === null, 'reason' => $why,
            'suggestions' => $why === null ? [] : $this->coupons->suggestions($code)]]);
    }

    public function coupon(Request $request, MarketerContentService $content): JsonResponse
    {
        $code = $request->validate(['code' => ['required', 'string', 'max:40']])['code'];
        $marketer = $this->coupons->create($this->marketer($request), $code);

        return response()->json(['message' => 'كوبونك جاهز ويشتغل من الحين.', 'data' => $this->payload($marketer->refresh(), $content)], 201);
    }

    /** He pressed «شارك» today. It only counts the days in a row; it never posts for him. */
    public function shared(Request $request): JsonResponse
    {
        $marketer = $this->marketer($request);
        DB::table('marketer_shares')->insertOrIgnore(['marketer_id' => $marketer->id, 'day' => now(MarketerLedger::ZONE)->toDateString(),
            'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['data' => $this->ledger->streak($marketer)]);
    }

    /** Asks support to pay the commission, with the numbers attached. One open request at a time. */
    public function payoutRequest(Request $request): JsonResponse
    {
        $marketer = $this->marketer($request);
        $s = $this->ledger->summary($marketer);
        $least = MarketerSetting::current()->min_payout;
        if ($s['balance'] < $least) {
            throw ValidationException::withMessages(['balance' => ['أقل مبلغ للصرف '.MarketerLedger::money($least).' ريال، ورصيدك الثابت '.MarketerLedger::money($s['balance']).'.']]);
        }

        return DB::transaction(function () use ($marketer, $s): JsonResponse {
            Marketer::query()->whereKey($marketer->id)->lockForUpdate()->first();
            if ($this->openRequest($marketer) !== null) {
                return response()->json(['message' => 'طلبك وصل من قبل، وننتظر رد الدعم.']);
            }
            $m = fn (float $v): string => MarketerLedger::money($v).' ريال';
            $details = "طلب صرف عمولة المسوّق {$marketer->name}، كوبون ".($marketer->coupon_code ?? 'بدون').".\nالرصيد الثابت: {$m($s['balance'])}\n"
                ."طلبات وصلت: {$s['delivered_orders']} · في الطريق: {$s['pending_orders']} · ملغية: {$s['cancelled_orders']}\n"
                ."مبيعات الكوبون: {$m($s['sales'])}\nعمولة ثابتة: {$m($s['commission'])} · مكافآت: {$m($s['rewards'])} · انصرف قبل: {$m($s['paid_out'])}";
            $number = 'ZS-MK-'.now()->format('ymdHis').'-'.$marketer->id;
            $at = now()->toISOString();
            PlatformRecord::query()->create(['resource' => 'support', 'external_key' => $number, 'status' => 'open',
                'created_by' => $marketer->user_id, 'updated_by' => $marketer->user_id,
                'payload' => ['ticket_number' => $number, 'subject' => 'صرف عمولة مسوّق: '.$marketer->name, 'details' => $details,
                    'requester_name' => $marketer->name, 'requester_email' => $marketer->user?->email, 'requester_phone' => $marketer->phone,
                    'requester_type' => 'customer', 'requester_user_id' => $marketer->user_id, 'priority' => 'medium', 'category' => 'marketer-payout',
                    'source' => 'zad_mobile_app', 'module' => 'support', 'status' => 'open', 'marketer_id' => $marketer->id,
                    'assigned_to_id' => null, 'assigned_to_name' => null, 'assigned_agent_type' => null, 'messages_count' => 1,
                    'messages' => [['id' => 1, 'sender_name' => $marketer->name, 'sender_type' => 'customer', 'message' => $details, 'created_at' => $at]],
                    'created_at' => $at]]);

            return response()->json(['message' => 'وصل طلبك للدعم ومعه تقريرك.'], 201);
        });
    }

    private function openRequest(Marketer $marketer): ?PlatformRecord
    {
        return PlatformRecord::query()->where('resource', 'support')->whereIn('status', ['open', 'pending', 'in_progress'])
            ->where('external_key', 'like', 'ZS-MK-%-'.$marketer->id)->latest('id')->first();
    }

    private function payload(Marketer $marketer, MarketerContentService $content): array
    {
        $settings = MarketerSetting::current();
        $contract = self::contract();
        $signed = $contract !== null && self::signed($marketer, $contract);
        $step = match (true) {
            in_array($marketer->status, ['suspended', 'cancelled'], true) => $marketer->status,
            ! $signed && $contract !== null => 'contract',
            $marketer->status !== 'active' => 'contract',
            $marketer->coupon_code === null => 'coupon',
            default => 'home',
        };
        $lines = $this->ledger->lines($marketer);
        $summary = $this->ledger->summary($marketer, $lines);
        unset($summary['zad_profit']); // ZAD Sync's own number
        $goals = collect($settings->goals)->sortBy('orders')->values();
        $next = $goals->first(fn (array $g): bool => (int) $g['orders'] > $summary['month_delivered']);
        $level = $goals->filter(fn (array $g): bool => (int) $g['orders'] <= $summary['month_delivered'])->count();

        return ['step' => $step, 'name' => $marketer->name, 'nickname' => $marketer->nickname, 'phone' => $marketer->phone, 'status' => $marketer->status,
            'coupon' => $marketer->coupon_code, 'coupon_on' => $marketer->coupon_on && $settings->enabled, 'terms' => $marketer->agreed(),
            'min_payout' => $settings->min_payout, 'message_frequency' => $marketer->message_frequency, 'messages_enabled' => $settings->messages_enabled,
            'summary' => $summary, 'goals' => $goals, 'next_goal' => $next === null ? null : [...$next, 'left' => (int) $next['orders'] - $summary['month_delivered']],
            'level' => ['برونزي', 'برونزي', 'فضي', 'ذهبي'][min(3, $level)], 'streak' => $this->ledger->streak($marketer),
            'rank' => $step === 'home' ? $this->ledger->rank($marketer) : null, 'task' => $step === 'home' ? $content->today($marketer) : null,
            'payout_requested' => $this->openRequest($marketer) !== null,
            'orders' => $lines->take(100)->map(fn (array $l): array => \Illuminate\Support\Arr::except($l, ['zad']))->values()];
    }

    private function profile(Request $request, bool $required): array
    {
        $need = $required ? 'required' : 'sometimes';
        $data = $request->validate([
            'name' => [$need, 'string', 'min:3', 'max:120'],
            'nickname' => [$need, 'string', 'min:2', 'max:40'],
            'phone' => [$need, 'string', 'max:30'],
        ]);
        $digits = substr(preg_replace('/\D/', '', $data['phone']) ?? '', -9);
        if (! preg_match('/^5\d{8}$/', $digits)) {
            throw ValidationException::withMessages(['phone' => ['اكتب رقم جوال سعودي صحيح.']]);
        }

        return ['name' => trim($data['name']), 'nickname' => trim($data['nickname']), 'phone' => '0'.$digits];
    }

    private function marketer(Request $request): Marketer
    {
        return Marketer::query()->where('user_id', $request->user()->id)->firstOrFail();
    }

    public static function contract(): ?RolePortalRecord
    {
        return RolePortalRecord::query()->where('role', 'marketer')->where('module', 'contract')->where('status', 'published')
            ->where(fn ($q) => $q->whereNull('effective_at')->orWhere('effective_at', '<=', now()))
            ->orderByDesc('version')->orderByDesc('id')->first();
    }

    public static function signed(Marketer $marketer, RolePortalRecord $contract): bool
    {
        return RolePortalRecord::query()->where('role', 'marketer')->where('module', 'contract-acceptance')->where('owner_type', Marketer::class)
            ->where('owner_id', $marketer->id)->where('version', $contract->version)->where('status', 'accepted')->exists();
    }
}
