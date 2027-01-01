<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\FamilyCashierGrant;
use App\Models\FamilyStoreGrant;
use App\Models\FamilyStorePlan;
use App\Models\FamilyStorePurchase;
use App\Models\ProductiveFamily;
use App\Models\SaleReceipt;
use App\Models\Store;
use App\Services\App\CashierZadService;
use App\Services\App\ManualCashierInvoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/** Owner governance for Cashier Zad: price, features, launch offer and Pro time. */
class CashierZadController extends Controller
{
    public function __construct(private readonly CashierZadService $cashier) {}

    public function settings(Request $request): JsonResponse
    {
        $this->owner($request);

        return response()->json(['data' => $this->cashier->settings()]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $this->owner($request);
        $keys = array_keys(CashierZadService::FEATURES);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:100'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'price' => ['sometimes', 'numeric', 'min:1', 'max:100000'],
            'duration_days' => ['sometimes', 'integer', 'between:1,3650'],
            'selling_enabled' => ['sometimes', 'boolean'],
            'periods' => ['sometimes', 'array:year,week,day'],
            'periods.*' => ['array:enabled,price'],
            'periods.*.enabled' => ['sometimes', 'boolean'],
            'periods.*.price' => ['sometimes', 'numeric', 'min:1', 'max:100000'],
            'available_for' => ['sometimes', 'array'],
            'available_for.*' => ['in:free,silver,gold'],
            'cashier_only_limit' => ['sometimes', 'integer', 'between:0,10000'],
            'staff_limit' => ['sometimes', 'integer', 'between:0,100'],
            'trial_enabled' => ['sometimes', 'boolean'],
            'trial_days' => ['sometimes', 'integer', 'between:0,60'],
            'compare_at_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000'],
            'screens_limit' => ['sometimes', 'integer', 'between:0,50'],
            'media_retention_days' => ['sometimes', 'integer', 'between:1,365'],
            'basic_for' => ['sometimes', 'array'],
            'basic_for.*' => ['in:free,silver,gold'],
            'features' => ['sometimes', 'array'],
            'features.*.basic' => ['sometimes', 'boolean'],
            'features.*.pro' => ['sometimes', 'boolean'],
            'launch_offer' => ['sometimes', 'array'],
            'launch_offer.enabled' => ['sometimes', 'boolean'],
            'launch_offer.plan' => ['sometimes', 'in:free,silver,gold,all'],
            'launch_offer.days' => ['sometimes', 'integer', 'between:1,365'],
            'launch_offer.until' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);
        abort_if(isset($data['features']) && array_diff(array_keys($data['features']), $keys) !== [], 422, 'ميزة غير معروفة.');

        $plan = DB::transaction(function () use ($data, $request): FamilyStorePlan {
            $plan = FamilyStorePlan::query()->where('code', CashierZadService::PLAN_CODE)->lockForUpdate()->firstOrFail();
            $before = $this->cashier->settings($plan);
            $caps = is_array($plan->capabilities) ? $plan->capabilities : [];
            foreach ($data['features'] ?? [] as $key => $row) {
                $caps['features'][$key] = array_replace($caps['features'][$key] ?? [], array_intersect_key($row, array_flip(['basic', 'pro'])));
            }
            foreach ($data['periods'] ?? [] as $key => $row) {
                if (isset($row['price'])) {
                    $row['price'] = number_format((float) $row['price'], 2, '.', '');
                }
                $caps['periods'][$key] = array_replace((array) ($caps['periods'][$key] ?? []), $row);
            }
            if (array_key_exists('available_for', $data)) {
                $caps['available_for'] = array_values(array_unique($data['available_for']));
            }
            if (array_key_exists('cashier_only_limit', $data)) {
                $caps['cashier_only_limit'] = $data['cashier_only_limit'];
            }
            foreach (['staff_limit', 'screens_limit', 'trial_enabled', 'trial_days', 'compare_at_price', 'media_retention_days'] as $key) {
                if (array_key_exists($key, $data)) {
                    $caps[$key] = $data[$key];
                }
            }
            if (array_key_exists('basic_for', $data)) {
                $caps['basic_for'] = array_values(array_unique($data['basic_for']));
            }
            if (isset($data['launch_offer'])) {
                $caps['launch_offer'] = array_replace((array) ($caps['launch_offer'] ?? []), $data['launch_offer']);
            }
            $plan->fill(array_filter([
                'name' => $data['name'] ?? null,
                'price' => isset($data['price']) ? number_format((float) $data['price'], 2, '.', '') : null,
                'duration_days' => $data['duration_days'] ?? null,
            ], fn ($v) => $v !== null));
            if (array_key_exists('description', $data)) {
                $plan->description = $data['description'];
            }
            if (array_key_exists('selling_enabled', $data)) {
                $plan->is_visible = $data['selling_enabled'];
            }
            $plan->capabilities = $caps;
            $plan->save();
            Log::info('cashier zad settings changed', ['by' => $request->user()->id, 'before' => $before, 'after' => $this->cashier->settings($plan)]);

            return $plan;
        });

        return response()->json(['message' => 'تم حفظ إعدادات كاشير زاد.', 'data' => $this->cashier->settings($plan)]);
    }

    public function subscribers(Request $request): JsonResponse
    {
        $this->owner($request);
        $grants = FamilyCashierGrant::query()->whereNull('revoked_at')->where('ends_at', '>', now())->get()->groupBy('productive_family_id');
        $basicFor = array_values(array_diff($this->cashier->settings()['basic_for'], ['free']));
        $invoices = FamilyStorePurchase::query()->whereIn('id', $grants->flatten()->pluck('purchase_id')->filter())->pluck('receipt_number', 'id');
        $gold = FamilyStoreGrant::query()->whereIn('plan_code', $basicFor ?: ['__none__'])->whereNull('revoked_at')
            ->where('starts_at', '<=', now())->where('ends_at', '>', now())->pluck('productive_family_id')->unique();
        $ids = $grants->keys()->merge($gold)->unique()->values();
        $families = ProductiveFamily::query()->whereIn('id', $ids)->get(['id', 'owner_name'])->keyBy('id');
        $stores = Store::query()->whereIn('productive_family_id', $ids)->get(['id', 'productive_family_id', 'name_ar'])->keyBy('productive_family_id');
        $monthStart = now('Asia/Riyadh')->startOfMonth()->utc();
        $sales = SaleReceipt::query()->where('sale_type', '!=', SaleReceipt::TYPE_PLATFORM)->where('status', 'paid')
            ->where('issued_at', '>=', $monthStart)->whereIn('productive_family_id', $ids)
            ->selectRaw('productive_family_id, count(*) as c, sum(total) as t')->groupBy('productive_family_id')->get()->keyBy('productive_family_id');

        $rows = $ids->map(function ($id) use ($grants, $gold, $families, $stores, $sales, $invoices): array {
            $active = ($grants[$id] ?? collect())->sortByDesc('ends_at');
            $current = $active->first(fn ($g) => $g->starts_at->lte(now()));

            return [
                'family_id' => $id,
                'family_name' => $families[$id]->owner_name ?? null,
                'store_name' => $stores[$id]->name_ar ?? null,
                'store_plan' => app(\App\Services\App\FamilyStorefrontService::class)
                    ->catalogEntitlement(ProductiveFamily::query()->find($id))['plan'] ?? 'free',
                'tier' => $active->isNotEmpty() ? 'pro' : 'basic',
                'source' => $current?->source ?? ($active->first()?->source ?? 'plan'),
                'ends_at' => $active->first()?->ends_at?->toISOString(),
                'grants' => $active->map(fn ($g) => ['id' => $g->id, 'source' => $g->source, 'starts_at' => $g->starts_at->toISOString(),
                    'ends_at' => $g->ends_at->toISOString(), 'reason' => $g->reason,
                    'purchase_id' => $g->purchase_id, 'invoice_number' => $invoices[$g->purchase_id] ?? null])->values(),
                'month_sales' => round((float) ($sales[$id]->t ?? 0), 2),
                'month_sales_count' => (int) ($sales[$id]->c ?? 0),
            ];
        })->sortByDesc('month_sales')->values();
        $paid = FamilyStorePurchase::query()->where('plan_code', CashierZadService::PLAN_CODE)->where('status', 'paid')
            ->where('paid_at', '>=', $monthStart)->sum('amount_halalas');

        return response()->json([
            'data' => $rows,
            'summary' => [
                'pro' => $rows->where('tier', 'pro')->count(),
                'pro_paid' => $rows->where('tier', 'pro')->where('source', 'purchase')->count(),
                'pro_launch' => $rows->where('tier', 'pro')->where('source', 'launch_offer')->count(),
                'basic' => $rows->where('tier', 'basic')->count(),
                'revenue_month' => round($paid / 100, 2),
                'direct_sales_month' => round((float) $rows->sum('month_sales'), 2),
            ],
            'families' => ProductiveFamily::query()->orderBy('owner_name')->limit(500)->get(['id', 'owner_name'])
                ->map(fn ($f) => ['id' => $f->id, 'name' => $f->owner_name, 'store' => Store::query()->where('productive_family_id', $f->id)->value('name_ar')]),
        ]);
    }

    public function grant(Request $request): JsonResponse
    {
        $this->owner($request);
        $data = $request->validate([
            'productive_family_id' => ['required', 'integer', 'exists:productive_families,id'],
            'duration' => ['required', 'integer', 'min:1', 'max:3650'],
            'duration_unit' => ['required', 'in:hours,days'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);
        $seconds = $data['duration'] * ($data['duration_unit'] === 'hours' ? 3600 : 86400);
        $grant = DB::transaction(function () use ($data, $seconds, $request): FamilyCashierGrant {
            ProductiveFamily::query()->whereKey($data['productive_family_id'])->lockForUpdate()->firstOrFail();

            return $this->cashier->addTime($data['productive_family_id'], $seconds, 'owner_grant', $data['reason'], null, $request->user()->id);
        });

        return response()->json(['message' => 'تم منح كاشير زاد برو.', 'data' => $grant], 201);
    }

    /** An invoice for a cashier the customer paid the owner directly: for a period given before, or for new time. */
    public function manualInvoice(Request $request, ManualCashierInvoiceService $invoices): JsonResponse
    {
        $this->owner($request);
        $data = $request->validate([
            'productive_family_id' => ['required', 'integer', 'exists:productive_families,id'],
            'grant_id' => ['nullable', 'integer'],
            'days' => ['required_without:grant_id', 'nullable', 'integer', 'between:1,3650'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:1', 'max:100000'],
            'method' => ['required', Rule::in(array_keys(ManualCashierInvoiceService::METHODS))],
            'request_id' => ['required', 'uuid'],
            'paid_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.now('Asia/Riyadh')->subYear()->toDateString(),
                'before_or_equal:'.now('Asia/Riyadh')->toDateString()],
        ], ['paid_on.before_or_equal' => 'تاريخ الدفع ما يكون في المستقبل.', 'paid_on.after_or_equal' => 'تاريخ الدفع قديم، تأكد من السنة.']);
        $purchase = $invoices->issue((int) $data['productive_family_id'], (int) round($data['amount'] * 100), $data['method'],
            $data['request_id'], $request->user()->id, $data['days'] ?? null, $data['grant_id'] ?? null, $data['paid_on'] ?? null);

        return response()->json(['message' => 'صدرت الفاتورة '.$purchase->receipt_number.'.', 'data' => [
            'id' => $purchase->id, 'number' => $purchase->receipt_number, 'duration_days' => $purchase->duration_days,
            'amount' => round($purchase->amount_halalas / 100, 2), 'ends_at' => $purchase->receipt_snapshot['ends_at'] ?? null,
        ]], 201);
    }

    public function revoke(Request $request, FamilyCashierGrant $grant): JsonResponse
    {
        $this->owner($request);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        abort_if($grant->revoked_at !== null, 422, 'المنحة ملغاة مسبقاً.');
        $grant->update(['revoked_at' => now(), 'revoked_by' => $request->user()->id, 'revocation_reason' => $data['reason']]);

        return response()->json(['message' => 'تم سحب كاشير زاد برو.']);
    }

    /** Deletes packaging photos older than N months for every store (records are kept). */
    public function purgeMedia(Request $request): JsonResponse
    {
        $this->owner($request);
        $data = $request->validate(['older_than_months' => ['required', 'integer', 'between:0,36']]);
        $count = app(\App\Services\App\CashierBatchService::class)->purgePhotos((int) $data['older_than_months'] * 30);

        return response()->json(['message' => "انحذفت {$count} صورة.", 'data' => ['deleted' => $count]]);
    }

    /** Every store using the cashier: «كاشير فقط» accounts and stores with the cashier, with staff and devices. */
    public function accounts(Request $request): JsonResponse
    {
        $this->owner($request);
        $q = trim((string) $request->query('q', ''));
        $type = (string) $request->query('type', '');
        $storeIds = \App\Models\CashierStaff::query()->select('store_id');
        $grantFamilies = \App\Models\FamilyCashierGrant::query()->select('productive_family_id');
        $stores = \App\Models\Store::query()->with('productiveFamily')
            ->where(fn ($w) => $w->where('status', \App\Services\App\CashierAccountService::STORE_STATUS)
                ->orWhereIn('id', $storeIds)->orWhereIn('productive_family_id', $grantFamilies))
            ->when($type === 'cashier_only', fn ($w) => $w->where('status', \App\Services\App\CashierAccountService::STORE_STATUS))
            ->when($type === 'store', fn ($w) => $w->where('status', '!=', \App\Services\App\CashierAccountService::STORE_STATUS))
            ->when($q !== '', function ($w) use ($q) {
                $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $q).'%';
                $w->where(fn ($x) => $x->where('name_ar', 'like', $like)
                    ->orWhereHas('productiveFamily', fn ($f) => $f->where('phone', 'like', $like)->orWhere('owner_name', 'like', $like)->orWhere('email', 'like', $like)));
            })
            ->latest('id')->limit(300)->get();
        $ids = $stores->pluck('id');
        $staff = \App\Models\CashierStaff::query()->whereIn('store_id', $ids)->whereNull('removed_at')->orderByRaw("role = 'owner' desc")->orderBy('id')->get()->groupBy('store_id');
        $devices = \App\Models\CashierDevice::query()->whereIn('store_id', $ids)->whereNull('revoked_at')
            ->selectRaw('store_id, count(*) as n, max(last_seen_at) as seen')->groupBy('store_id')->get()->keyBy('store_id');

        $rows = $stores->map(function (\App\Models\Store $store) use ($staff, $devices) {
            $family = $store->productiveFamily;
            $pro = $family ? $this->cashier->activeProGrant($family->id) : null;
            $members = $staff->get($store->id, collect());
            $seen = collect([$devices->get($store->id)?->seen, $members->max('last_seen_at')])->filter()->max();

            return [
                'store_id' => $store->id,
                'store_name' => $store->name_ar,
                'type' => \App\Services\App\CashierAccountService::isCashierOnly($store) ? 'cashier_only' : 'store',
                'store_status' => $store->status,
                'owner_name' => $family?->owner_name,
                'phone' => $family?->phone,
                'email' => $family?->email,
                'family_id' => $family?->id,
                'created_at' => $store->created_at?->toISOString(),
                'pro' => $pro !== null,
                'trial' => $pro?->source === 'trial',
                'pro_ends_at' => $pro?->ends_at?->toISOString(),
                'last_seen_at' => $seen ? \Illuminate\Support\Carbon::parse($seen)->toISOString() : null,
                'devices' => (int) ($devices->get($store->id)?->n ?? 0),
                'staff' => $members->map(fn ($m) => [
                    'id' => $m->id, 'name' => $m->name, 'role' => $m->role, 'active' => (bool) $m->active,
                    'has_pin' => $m->pin_hash !== null, 'last_seen_at' => $m->last_seen_at?->toISOString(),
                ])->values(),
            ];
        })->values();

        return response()->json([
            'data' => $rows,
            'summary' => [
                'total' => $rows->count(),
                'cashier_only' => $rows->where('type', 'cashier_only')->count(),
                'with_store' => $rows->where('type', 'store')->count(),
                'pro' => $rows->where('pro', true)->count(),
            ],
        ]);
    }

    /** Support: a new 4-digit PIN, shown once. The old PIN is never readable. */
    public function resetPin(Request $request, \App\Models\Store $store): JsonResponse
    {
        $this->owner($request);
        $data = $request->validate(['staff_id' => ['nullable', 'integer']]);
        [$staff, $pin] = app(\App\Services\App\CashierAccountService::class)->resetPin($store, $data['staff_id'] ?? null);
        \Illuminate\Support\Facades\Log::info('cashier pin reset by support', ['store_id' => $store->id, 'staff_id' => $staff->id, 'by' => $request->user()?->id]);

        return response()->json([
            'message' => "رمز جديد لـ {$staff->name}. أعطه للعميل، ويقدر يغيّره من داخل الكاشير.",
            'data' => ['pin' => $pin, 'staff_id' => $staff->id, 'staff_name' => $staff->name, 'phone' => $store->productiveFamily?->phone],
        ]);
    }

    private function owner(Request $request): void
    {
        abort_unless($request->user()?->isPlatformOwner(), 403, 'إدارة كاشير زاد خاصة بمالك المنصة.');
    }
}
