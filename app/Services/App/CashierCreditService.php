<?php

namespace App\Services\App;

use App\Models\CashierCreditCustomer;
use App\Models\CashierCreditEntry;
use App\Models\SaleReceipt;
use App\Models\SaleReturn;
use App\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «دفتر الآجل» of a cashier shop: sell now, get paid later. The shop decides who gets credit and how much,
 * and collects it itself. Zad Sync does not lend, guarantee or collect.
 */
class CashierCreditService
{
    public const METHOD = 'credit';

    public const PAY_METHODS = ['cash' => 'كاش', 'network' => 'شبكة', 'transfer' => 'تحويل', 'apple_pay' => 'Apple Pay', 'other' => 'أخرى'];

    public const KINDS = ['sale' => 'بيع آجل', 'payment' => 'سداد', 'return' => 'مرتجع', 'opening' => 'رصيد سابق', 'adjust' => 'تصحيح'];

    public const TZ = 'Asia/Riyadh';

    private static ?bool $ready = null;

    public function __construct(
        private readonly CashierZadService $cashier,
        private readonly FeatureRollout $rollout,
    ) {}

    public function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('cashier_credit_entries');
    }

    /** New credit sales: the feature is open for this shop and its Pro subscription runs. */
    public function open(Store $store): bool
    {
        return $this->ready() && $this->rollout->on('credit_book', $store)
            && (bool) ($this->cashier->entitlement($store->productiveFamily)['features']['credit_book'] ?? false);
    }

    /** The book stays readable, and debts can be collected, even after new credit is closed. */
    public function usable(Store $store): bool
    {
        return $this->ready() && ($this->open($store)
            || CashierCreditCustomer::query()->where('store_id', $store->id)->exists());
    }

    public function saveCustomer(Store $store, array $data, ?CashierCreditCustomer $customer = null): CashierCreditCustomer
    {
        $phone = CashierGrowthService::normalizePhone($data['phone'] ?? $customer?->phone);
        abort_if($phone === null, 422, 'اكتب جوال العميل صحيح، مثل 05XXXXXXXX.');
        $name = trim((string) ($data['name'] ?? $customer?->name));
        $same = CashierCreditCustomer::query()->where('store_id', $store->id)->where('phone', $phone)
            ->when($customer, fn ($q) => $q->whereKeyNot($customer->id))->get();
        abort_if($same->contains('name', $name), 422, 'هذا العميل مسجل بنفس الاسم والجوال. لو فرع ثاني، اكتب اسم الفرع مع الاسم.');
        // One owner, several branches: the same phone again is asked about once, so nobody is opened twice by mistake.
        $phoneChanged = $customer === null || $customer->phone !== $phone;
        abort_if($same->isNotEmpty() && $phoneChanged && empty($data['another_branch']), 422, 'هذا الجوال مسجل باسم «'.$same->first()?->name.'».');
        if (isset($data['name'])) {
            $data['name'] = $name;
        }
        $customer ??= new CashierCreditCustomer(['store_id' => $store->id]);
        $customer->fill(array_intersect_key($data, array_flip(['name', 'credit_limit', 'note', 'stopped'])) + ['phone' => $phone])->save();

        return $customer;
    }

    /** Writes the debt of a credit sale. Runs inside the sale's own transaction, so neither exists without the other. */
    public function recordSale(CashierCreditCustomer $customer, SaleReceipt $receipt, ?string $dueOn, array $actor): CashierCreditEntry
    {
        $locked = CashierCreditCustomer::query()->whereKey($customer->id)->lockForUpdate()->firstOrFail();
        abort_if($locked->stopped, 422, 'الآجل موقوف لـ «'.$locked->name.'».');
        $balance = $this->balance($locked->id);
        $total = (float) $receipt->total;
        abort_if($total <= 0, 422, 'المبلغ صفر، ما يحتاج آجل.');
        if ($locked->credit_limit !== null && round($balance + $total, 2) > (float) $locked->credit_limit) {
            $left = max(0, round((float) $locked->credit_limit - $balance, 2));
            abort(422, 'تجاوز حد «'.$locked->name.'». باقي له '.self::money($left).' ر.س من '.self::money((float) $locked->credit_limit).'.');
        }

        return $this->write($locked, 'sale', $total, $actor + ['sale_receipt_id' => $receipt->id, 'due_on' => $dueOn]);
    }

    /** The goods came back: the same amount comes off what the customer owes. */
    public function recordReturn(SaleReceipt $receipt, SaleReturn $return, array $actor): void
    {
        $sale = CashierCreditEntry::query()->where('sale_receipt_id', $receipt->id)->where('kind', 'sale')->first();
        if ($sale) {
            $customer = CashierCreditCustomer::query()->whereKey($sale->customer_id)->lockForUpdate()->firstOrFail();
            $this->write($customer, 'return', -(float) $return->total, $actor + ['sale_receipt_id' => $receipt->id, 'sale_return_id' => $return->id]);
        }
    }

    public function pay(CashierCreditCustomer $customer, float $amount, string $method, ?string $note, array $actor): CashierCreditEntry
    {
        return DB::transaction(function () use ($customer, $amount, $method, $note, $actor): CashierCreditEntry {
            $locked = CashierCreditCustomer::query()->whereKey($customer->id)->lockForUpdate()->firstOrFail();
            $balance = $this->balance($locked->id);
            abort_if($balance <= 0, 422, 'ما عليه شي لـ «'.$locked->name.'».');
            // A second tap on the same payment is not a second payment.
            abort_if(CashierCreditEntry::query()->where('customer_id', $locked->id)->where('kind', 'payment')->where('method', $method)
                ->where('amount', round(-$amount, 2))->where('created_at', '>=', now()->subSeconds(10))->exists(), 409, 'هذا السداد مسجل قبل لحظات.');
            abort_if(round($amount, 2) > $balance, 422, 'المبلغ أكثر من اللي عليه ('.self::money($balance).' ر.س).');

            return $this->write($locked, 'payment', -$amount, $actor + ['method' => $method, 'note' => $note]);
        });
    }

    /** Owner only: a debt from before Zad Sync, or a write-off / correction with its reason. */
    public function adjust(CashierCreditCustomer $customer, string $kind, float $amount, string $note, array $actor): CashierCreditEntry
    {
        return DB::transaction(function () use ($customer, $kind, $amount, $note, $actor): CashierCreditEntry {
            $locked = CashierCreditCustomer::query()->whereKey($customer->id)->lockForUpdate()->firstOrFail();
            abort_if($amount < 0 && round($this->balance($locked->id) + $amount, 2) < 0, 422, 'الخصم أكثر من اللي عليه.');

            return $this->write($locked, $kind, $amount, $actor + ['note' => $note]);
        });
    }

    /** Owner only: undoes a payment written by mistake with an opposite line. Both stay in the book. */
    public function reversePayment(CashierCreditEntry $entry, string $note, array $actor): CashierCreditEntry
    {
        return DB::transaction(function () use ($entry, $note, $actor): CashierCreditEntry {
            $locked = CashierCreditCustomer::query()->whereKey($entry->customer_id)->lockForUpdate()->firstOrFail();
            abort_unless($entry->kind === 'payment' && $entry->reverses_id === null, 422, 'التراجع يكون عن السداد بس.');
            abort_if(CashierCreditEntry::query()->where('reverses_id', $entry->id)->exists(), 422, 'تراجعت عن هذا السداد من قبل.');

            return $this->write($locked, 'payment', -(float) $entry->amount, $actor + ['method' => $entry->method, 'note' => $note, 'reverses_id' => $entry->id]);
        });
    }

    public function balance(int $customerId): float
    {
        return round((float) CashierCreditEntry::query()->where('customer_id', $customerId)->sum('amount'), 2);
    }

    /** Everyone who has an account, who owes most first, with what is late. */
    public function book(Store $store, ?string $search = null): array
    {
        $today = now(self::TZ)->toDateString();
        $customers = CashierCreditCustomer::query()->where('store_id', $store->id)->orderBy('name')->get();
        $entries = CashierCreditEntry::query()->where('store_id', $store->id)->orderBy('id')->get()->groupBy('customer_id');
        $rows = $customers->map(fn (CashierCreditCustomer $c): array => $this->customerRow($c, $entries->get($c->id, collect()), $today));
        $totals = [
            'owed' => round((float) $rows->sum(fn ($r) => max(0, $r['balance'])), 2),
            'overdue' => round((float) $rows->sum('overdue'), 2),
            'customers' => $rows->where('balance', '>', 0)->count(),
            'late_customers' => $rows->where('overdue', '>', 0)->count(),
        ];
        $q = trim((string) $search);
        if ($q !== '') {
            $digits = ltrim((string) preg_replace('/\D+/', '', $q), '0');
            $rows = $rows->filter(fn ($r) => mb_stripos($r['name'], $q) !== false || ($digits !== '' && str_contains($r['phone'], $digits)));
        }

        return ['open' => $this->open($store), 'totals' => $totals,
            'customers' => $rows->sortByDesc(fn ($r) => [$r['overdue'], $r['balance']])->values()];
    }

    public function statement(Store $store, CashierCreditCustomer $customer): array
    {
        $entries = CashierCreditEntry::query()->where('customer_id', $customer->id)->orderBy('id')->get();
        $numbers = SaleReceipt::query()->whereIn('id', $entries->pluck('sale_receipt_id')->filter())->pluck('number', 'id');
        $reversed = $entries->pluck('reverses_id')->filter()->flip();
        $running = 0.0;
        $lines = $entries->map(function (CashierCreditEntry $e) use (&$running, $numbers, $reversed): array {
            $running = round($running + (float) $e->amount, 2);

            return ['id' => $e->id, 'kind' => $e->kind,
                'label' => $e->reverses_id ? 'تراجع عن سداد' : (self::KINDS[$e->kind] ?? $e->kind),
                'amount' => (float) $e->amount, 'balance' => $running,
                'method_label' => $e->method ? (self::PAY_METHODS[$e->method] ?? $e->method) : null,
                'receipt_number' => $numbers[$e->sale_receipt_id] ?? null, 'due_on' => $e->due_on?->toDateString(),
                'note' => $e->note, 'staff_name' => $e->staff_name, 'at' => $e->created_at?->toISOString(),
                'can_reverse' => $e->kind === 'payment' && $e->reverses_id === null && ! $reversed->has($e->id)];
        });
        $row = $this->customerRow($customer, $entries, now(self::TZ)->toDateString());

        return ['customer' => $row, 'lines' => $lines->reverse()->values(),
            'methods' => collect(self::PAY_METHODS)->map(fn ($l, $k) => ['key' => $k, 'label' => $l])->values(),
            // The shop sends it from its own WhatsApp; nothing goes out by itself.
            'reminder' => $row['balance'] > 0 ? [
                'phone' => $customer->phone,
                'text' => 'السلام عليكم '.$customer->name."،\nتذكير ودي من ".$store->name_ar.': باقي في حسابك '.self::money($row['balance']).' ر.س'
                    .($row['overdue'] > 0 ? '، منها '.self::money($row['overdue']).' ر.س حان موعدها' : '').".\nيعطيك العافية.",
            ] : null];
    }

    /** What was collected between two moments, by method, for closing the day and the shift. */
    public function collected(Store $store, Carbon $from, Carbon $to): Collection
    {
        return $this->ready() ? $this->payments(CashierCreditEntry::query()->where('store_id', $store->id)->whereBetween('created_at', [$from, $to])) : collect();
    }

    public function collectedInShift(int $shiftId): Collection
    {
        return $this->ready() ? $this->payments(CashierCreditEntry::query()->where('shift_id', $shiftId)) : collect();
    }

    private function payments($query): Collection
    {
        return $query->where('kind', 'payment')->get(['method', 'amount'])->groupBy('method')
            ->map(fn (Collection $g, string $m): array => ['method' => $m, 'label' => self::PAY_METHODS[$m] ?? $m, 'count' => $g->count(),
                'total' => round(-(float) $g->sum('amount'), 2)])->values();
    }

    /** Payments close the oldest debts first, so what is left tells what is late. */
    private function customerRow(CashierCreditCustomer $c, Collection $entries, string $today): array
    {
        $balance = round((float) $entries->sum('amount'), 2);
        $open = max(0, $balance);
        $overdue = 0.0;
        $next = null;
        foreach ($entries->filter(fn ($e) => (float) $e->amount > 0 && $e->kind !== 'payment')->reverse() as $e) {
            if ($open <= 0) {
                break;
            }
            $part = min($open, (float) $e->amount);
            $open = round($open - $part, 2);
            $due = $e->due_on?->toDateString();
            if ($due !== null && $due < $today) {
                $overdue += $part;
            } elseif ($due !== null) {
                $next = $next === null || $due < $next ? $due : $next;
            }
        }

        return ['id' => $c->id, 'name' => $c->name, 'phone' => $c->phone, 'note' => $c->note, 'stopped' => $c->stopped,
            'credit_limit' => $c->credit_limit === null ? null : (float) $c->credit_limit,
            'balance' => $balance, 'overdue' => round($overdue, 2), 'next_due_on' => $next,
            'last_at' => $entries->last()?->created_at?->toISOString()];
    }

    private function write(CashierCreditCustomer $customer, string $kind, float $amount, array $extra): CashierCreditEntry
    {
        return CashierCreditEntry::query()->create(['store_id' => $customer->store_id, 'customer_id' => $customer->id, 'kind' => $kind,
            'amount' => round($amount, 2)] + $extra);
    }

    public static function money(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }
}
