<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\SaleReceipt;
use App\Services\App\CashierContext;
use App\Services\App\CashierStaffService;
use App\Services\App\ZadAi\ZadAiFoodLibrary;
use App\Services\App\ZadAi\ZadAiLanguage;
use App\Services\App\ZadAi\ZadAiService;
use App\Services\App\ZadAi\ZadAiSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * «زاد AI» in the cashier (standalone, family and partner stores alike). The store always comes
 * from the signed-in cashier context, never from the request, so one store can never read another.
 * Owner, or staff with the «reports» permission, from their own account (not a shared shop device).
 * Optional owner PIN (X-ZadAi-Pin) locks it; settings are owner-only.
 */
final class ZadAiController extends Controller
{
    public function __construct(private readonly CashierStaffService $staff, private readonly ZadAiService $ai) {}

    private function ctx(Request $request): CashierContext
    {
        $ctx = $this->staff->resolve($request);
        abort_unless(ZadAiService::allowed($ctx), 403, 'زاد AI للمالك ومن عنده صلاحية التقارير، من حسابه الخاص.');

        return $ctx;
    }

    private function unlocked(Request $request, CashierContext $ctx): bool
    {
        return ZadAiSettings::pinOk(ZadAiSettings::get((int) $ctx->store->id), $request->header('X-ZadAi-Pin'));
    }

    public function index(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $base = ['name' => 'زاد AI', 'tagline' => 'مساعدك الذكي', 'store_name' => $ctx->store->name_ar, 'is_owner' => $ctx->isOwner()];
        if (! $this->unlocked($request, $ctx)) {
            return response()->json(['data' => $base + ['locked' => true]]);
        }
        DB::table('zad_ai_access_log')->insert(['store_id' => $ctx->store->id, 'staff_key' => $ctx->staff && ! $ctx->staff->isOwner() ? 's'.$ctx->staff->id : 'owner',
            'name' => $ctx->staff?->name ?? 'المالك', 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['data' => $base + [
            'locked' => false,
            'messages' => $this->ai->history($ctx),
            'chips' => ZadAiService::CHIPS,
            'keep_hours' => ZadAiService::KEEP_HOURS,
            'library_items' => ZadAiFoodLibrary::count(),
        ]]);
    }

    public function unlock(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $data = $request->validate(['pin' => ['required', 'string', 'max:12']]);
        abort_unless(ZadAiSettings::pinOk(ZadAiSettings::get((int) $ctx->store->id), $data['pin']), 422, 'الرمز غلط.');

        return response()->json(['message' => 'تم']);
    }

    public function ask(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        abort_unless($this->unlocked($request, $ctx), 423, 'زاد AI مقفل برمز المالك.');
        $data = $request->validate(['text' => ['required', 'string', 'min:1', 'max:500']]);

        return response()->json(['data' => $this->ai->ask($ctx, trim($data['text']))]);
    }

    public function clear(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        abort_unless($this->unlocked($request, $ctx), 423, 'زاد AI مقفل برمز المالك.');
        $this->ai->clear($ctx);

        return response()->json(['message' => 'انحذفت الدردشة.']);
    }

    /** «من وين جاب الرقم؟»: the paid receipts behind a sales answer (same store, same days). */
    public function receipts(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        abort_unless($this->unlocked($request, $ctx), 423, 'زاد AI مقفل برمز المالك.');
        $data = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $from = Carbon::parse($data['from'], ZadAiLanguage::TZ)->startOfDay();
        $to = Carbon::parse($data['to'], ZadAiLanguage::TZ)->endOfDay();
        abort_if($from->diffInDays($to) > 92, 422, 'اختر ٣ شهور أو أقل.');
        $q = SaleReceipt::query()->where('store_id', $ctx->store->id)->where('status', 'paid')->whereBetween('issued_at', [$from->copy()->utc(), $to->copy()->utc()]);

        return response()->json(['data' => [
            'count' => (clone $q)->count(),
            'total' => round((float) (clone $q)->sum('total'), 2),
            'items' => $q->orderByDesc('issued_at')->limit(200)->get(['number', 'issued_at', 'total', 'payment_method', 'staff_name', 'public_token'])
                ->map(fn ($r) => ['number' => $r->number, 'at' => Carbon::parse($r->issued_at)->setTimezone(ZadAiLanguage::TZ)->format('j/n H:i'),
                    'total' => (float) $r->total, 'method' => $r->payment_method, 'by' => $r->staff_name ?: 'المالك',
                    'url' => $r->public_token ? url('/r/'.$r->public_token) : null])->all(),
        ]]);
    }

    public function settings(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        abort_unless($ctx->isOwner(), 403, 'إعدادات زاد AI للمالك فقط.');
        $id = (int) $ctx->store->id;
        $s = ZadAiSettings::get($id);
        if ($request->isMethod('put')) {
            abort_unless($this->unlocked($request, $ctx), 423, 'زاد AI مقفل برمز المالك.');
            $d = $request->validate([
                'fixed_costs' => ['sometimes', 'array'],
                'fixed_costs.rent' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
                'fixed_costs.salaries' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
                'fixed_costs.utilities' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
                'fixed_costs.other' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
                'goal_monthly' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000000'],
                'morning_enabled' => ['sometimes', 'boolean'],
                'weekly_enabled' => ['sometimes', 'boolean'],
                'alerts_enabled' => ['sometimes', 'boolean'],
                'pin' => ['sometimes', 'nullable', 'string', 'regex:/^\d{4,6}$/'],
            ], ['pin.regex' => 'الرمز ٤ إلى ٦ أرقام.']);
            foreach (['rent', 'salaries', 'utilities', 'other'] as $k) {
                if (array_key_exists($k, $d['fixed_costs'] ?? [])) {
                    $s['fixed_costs'][$k] = (float) ($d['fixed_costs'][$k] ?? 0);
                }
            }
            if (array_key_exists('goal_monthly', $d)) {
                $s['goal_monthly'] = (float) ($d['goal_monthly'] ?? 0);
            }
            foreach (['morning_enabled', 'weekly_enabled', 'alerts_enabled'] as $k) {
                if (array_key_exists($k, $d)) {
                    $s[$k] = (bool) $d[$k];
                }
            }
            if (array_key_exists('pin', $d)) {
                $s['lock_pin_hash'] = $d['pin'] ? Hash::make($d['pin']) : null;
            }
            $s = ZadAiSettings::save($id, $s);
        }

        return response()->json(['data' => ZadAiSettings::public($s) + [
            'access_log' => DB::table('zad_ai_access_log')->where('store_id', $id)->orderByDesc('id')->limit(20)->get()
                ->map(fn ($l) => ['name' => $l->name, 'at' => Carbon::parse($l->created_at, 'UTC')->setTimezone(ZadAiLanguage::TZ)->format('j/n H:i')])->all(),
        ]]);
    }

    /**
     * «اعرضه عرض اليوم»: puts a product on the menu screens' offer card with a discount, after the
     * owner confirms in the app. Only the screens' card changes; the cashier applies the discount.
     */
    public function offer(Request $request, \App\Services\App\CashierScreenService $screens): JsonResponse
    {
        $ctx = $this->ctx($request);
        abort_unless($ctx->isOwner(), 403, 'العروض على الشاشات للمالك.');
        abort_unless($this->unlocked($request, $ctx), 423, 'زاد AI مقفل برمز المالك.');
        $d = $request->validate(['product_id' => ['required', 'integer'], 'percent' => ['required', 'integer', 'between:5,50']]);
        $product = \App\Models\Product::query()->where('store_id', $ctx->store->id)->whereNull('deleted_at')->findOrFail($d['product_id']);
        abort_unless($screens->enabled($ctx->store), 403, 'شاشات المنيو من مزايا كاشير زاد برو.');
        $price = round((float) $product->price * (100 - $d['percent']) / 100, 2);
        $screens->saveMenu($ctx->store, [
            'show_offer' => true,
            'offer_product_id' => (int) $product->id,
            'offer_title' => 'عرض اليوم 🔥',
            'offer_text' => mb_substr($product->name_ar.' خصم '.$d['percent'].'٪', 0, 90),
            'offer_price' => mb_substr(rtrim(rtrim(number_format($price, 2, '.', ''), '0'), '.').' ر.س', 0, 30),
        ]);

        return response()->json(['message' => 'انعرض «'.$product->name_ar.'» على شاشات المنيو بسعر '.ZadAiService::money($price).'. طبّق الخصم في الكاشير وقت البيع.']);
    }
}
