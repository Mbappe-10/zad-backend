<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\CashierCreditCustomer;
use App\Models\CashierCreditEntry;
use App\Services\App\CashierContext;
use App\Services\App\CashierCreditService;
use App\Services\App\CashierStaffService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** «دفتر الآجل»: who owes the shop, paying back, and the customer's statement. */
class CashierCreditController extends Controller
{
    public function __construct(
        private readonly CashierCreditService $credit,
        private readonly CashierStaffService $staff,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $q = $request->validate(['q' => ['nullable', 'string', 'max:60']])['q'] ?? null;

        return response()->json(['data' => $this->credit->book($ctx->store, $q)]);
    }

    public function show(Request $request, CashierCreditCustomer $customer): JsonResponse
    {
        $ctx = $this->ctx($request, $customer);

        return response()->json(['data' => $this->credit->statement($ctx->store, $customer)]);
    }

    /** An employee may open an account; the limit, stopping it and old debts belong to the owner. */
    public function save(Request $request, ?CashierCreditCustomer $customer = null): JsonResponse
    {
        $customer = $customer?->exists ? $customer : null;
        $ctx = $this->ctx($request, $customer);
        abort_if($customer === null && ! $this->credit->open($ctx->store), 403, 'دفتر الآجل ما انفتح لمحلك لسه.');
        $data = $request->validate([
            'name' => [$customer ? 'sometimes' : 'required', 'string', 'min:2', 'max:120'],
            'phone' => [$customer ? 'sometimes' : 'required', 'string', 'max:20'],
            'credit_limit' => ['sometimes', 'nullable', 'numeric', 'min:1', 'max:1000000'],
            'note' => ['sometimes', 'nullable', 'string', 'max:200'],
            'stopped' => ['sometimes', 'boolean'],
            // The owner of the phone has more than one branch, each with its own account.
            'another_branch' => ['sometimes', 'boolean'],
            'opening_balance' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:1000000'],
        ]);
        if (! $ctx->isOwner()) {
            abort_if($customer !== null || array_intersect_key($data, array_flip(['credit_limit', 'stopped', 'opening_balance'])) !== [], 403,
                'الحد والإيقاف والرصيد السابق لصاحب المحل.');
        }
        $saved = $this->credit->saveCustomer($ctx->store, $data, $customer);
        if ($customer === null && ! empty($data['opening_balance'])) {
            $this->credit->adjust($saved, 'opening', (float) $data['opening_balance'], 'رصيد من قبل زاد سينك', $this->actor($ctx));
        }

        return response()->json(['message' => 'تم حفظ العميل.', 'data' => $this->credit->statement($ctx->store, $saved->refresh())], $customer ? 200 : 201);
    }

    public function pay(Request $request, CashierCreditCustomer $customer): JsonResponse
    {
        $ctx = $this->ctx($request, $customer);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,2'],
            'method' => ['required', Rule::in(array_keys(CashierCreditService::PAY_METHODS))],
            'note' => ['nullable', 'string', 'max:200'],
        ]);
        $this->credit->pay($customer, (float) $data['amount'], $data['method'], $data['note'] ?? null, $this->actor($ctx, needsShift: true));

        return response()->json(['message' => 'تم تسجيل السداد.', 'data' => $this->credit->statement($ctx->store, $customer)], 201);
    }

    public function adjust(Request $request, CashierCreditCustomer $customer): JsonResponse
    {
        $ctx = $this->ctx($request, $customer);
        abort_unless($ctx->isOwner(), 403, 'التصحيح لصاحب المحل.');
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'not_in:0', 'between:-1000000,1000000', 'decimal:0,2'],
            'note' => ['required', 'string', 'min:3', 'max:200'],
        ], ['note.required' => 'اكتب سبب التصحيح.']);
        $this->credit->adjust($customer, 'adjust', (float) $data['amount'], $data['note'], $this->actor($ctx));

        return response()->json(['message' => 'تم التصحيح.', 'data' => $this->credit->statement($ctx->store, $customer)], 201);
    }

    public function reverse(Request $request, CashierCreditEntry $entry): JsonResponse
    {
        $customer = CashierCreditCustomer::query()->findOrFail($entry->customer_id);
        $ctx = $this->ctx($request, $customer);
        abort_unless($ctx->isOwner(), 403, 'التراجع عن السداد لصاحب المحل.');
        $note = $request->validate(['note' => ['required', 'string', 'min:3', 'max:200']], ['note.required' => 'اكتب سبب التراجع.'])['note'];
        $this->credit->reversePayment($entry, $note, $this->actor($ctx, needsShift: true));

        return response()->json(['message' => 'تم التراجع عن السداد.', 'data' => $this->credit->statement($ctx->store, $customer)], 201);
    }

    private function ctx(Request $request, ?CashierCreditCustomer $customer = null): CashierContext
    {
        $ctx = $this->staff->resolve($request);
        abort_if($customer !== null && $customer->store_id !== $ctx->store->id, 404);
        abort_unless($ctx->can('credit'), 403, 'ما عندك صلاحية الآجل.');
        abort_unless($this->credit->usable($ctx->store), 403, 'دفتر الآجل ما انفتح لمحلك لسه.');

        return $ctx;
    }

    private function actor(CashierContext $ctx, bool $needsShift = false): array
    {
        $shift = $this->staff->openShift($ctx);
        abort_if($needsShift && $shift === null && ! $ctx->isOwner(), 422, 'افتح الوردية أول.');

        return ['staff_id' => $ctx->staff?->id, 'staff_name' => $ctx->staff?->name, 'shift_id' => $shift?->id];
    }
}
