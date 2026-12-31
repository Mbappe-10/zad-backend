<?php

namespace App\Services\App;

use App\Models\CashierCourierJob;
use App\Models\PlatformControl;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\Wallet;
use App\Models\WalletTopup;
use App\Models\WalletTransaction;
use App\Services\FinancialService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * «محفظة المحل»: one balance with two parts, sales and deposit. A courier is paid from the deposit first, then
 * from sales. Only sales money can be withdrawn. A standalone cashier has the same wallet, without sales.
 */
class ShopWalletService
{
    public const SECTION = 'shop_wallet';

    public const DEFAULTS = ['bank_name' => '', 'account_name' => '', 'iban' => '', 'minimum' => 50, 'maximum' => 5000];

    private static ?bool $ready = null;

    public function __construct(private readonly FinancialService $financial) {}

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('cashier_courier_jobs') && Schema::hasColumn('wallets', 'deposit_balance');
    }

    /** @return array{bank_name: string, account_name: string, iban: string, minimum: float, maximum: float} */
    public function bank(): array
    {
        return array_intersect_key((array) (PlatformControl::cachedValues()[self::SECTION] ?? []), self::DEFAULTS) + self::DEFAULTS;
    }

    public function saveBank(array $data, ?int $by): void
    {
        $control = PlatformControl::query()->firstOrNew(['section' => self::SECTION]);
        $control->value = array_intersect_key($data, self::DEFAULTS) + (array) ($control->value ?? []);
        $control->updated_by = $by;
        $control->save();
    }

    public function wallet(Store $store): Wallet
    {
        return Wallet::query()->firstOrCreate(
            ['owner_type' => ProductiveFamily::class, 'owner_id' => $store->productive_family_id, 'currency' => 'SAR'],
            ['available_balance' => 0, 'pending_balance' => 0, 'is_frozen' => false],
        );
    }

    /** @return array{total: float, deposit: float, sales: float, pending: float} */
    public static function parts(Wallet $wallet): array
    {
        $total = round((float) $wallet->available_balance, 2);
        $deposit = max(0.0, min(round((float) ($wallet->deposit_balance ?? 0), 2), $total));

        return ['total' => $total, 'deposit' => $deposit, 'sales' => round($total - $deposit, 2), 'pending' => round((float) $wallet->pending_balance, 2)];
    }

    public function summary(Store $store): array
    {
        $wallet = $this->wallet($store)->fresh();
        $bank = $this->bank();

        return [
            'balance' => self::parts($wallet),
            'frozen' => (bool) $wallet->is_frozen,
            // Shown only when the platform owner wrote a full account.
            'bank' => $bank['iban'] !== '' && $bank['account_name'] !== '' ? $bank : null,
            'topups' => WalletTopup::query()->where('store_id', $store->id)->latest('id')->limit(10)->get()->map(fn (WalletTopup $t) => $this->topupRow($t)),
            'lines' => WalletTransaction::query()->where('wallet_id', $wallet->id)->where('amount', '>', 0)->latest('id')->limit(40)->get()
                ->map(fn (WalletTransaction $t): array => ['id' => $t->id, 'amount' => (float) $t->amount, 'in' => ! in_array($t->type, ['courier_ride', 'manual_debit'], true),
                    'kind' => match (true) {
                        str_starts_with($t->type, 'deposit') => 'إيداع',
                        $t->type === 'courier_ride' => 'مندوب',
                        $t->type === 'courier_refund' => 'مندوب مسترجع',
                        str_starts_with($t->type, 'order_settlement') => 'مبيعات',
                        default => 'تعديل من الإدارة',
                    },
                    'text' => $t->description, 'pending' => $t->status === 'pending', 'at' => $t->created_at?->toISOString()]),
        ];
    }

    public function requestTopup(Store $store, float $amount, string $sender, ?int $userId): WalletTopup
    {
        $bank = $this->bank();
        abort_if($bank['iban'] === '', 422, 'الإيداع بالتحويل ما انفتح لسه.');
        abort_if($amount < (float) $bank['minimum'] || $amount > (float) $bank['maximum'], 422,
            'المبلغ من '.CashierCreditService::money((float) $bank['minimum']).' إلى '.CashierCreditService::money((float) $bank['maximum']).' ر.س.');
        abort_if(WalletTopup::query()->where('store_id', $store->id)->where('status', 'pending')->count() >= 3, 422, 'عندك 3 تحويلات تنتظر التأكيد. انتظر واحد منها أول.');
        do {
            $code = 'ZD'.random_int(100000, 999999);
        } while (WalletTopup::query()->where('code', $code)->exists());

        return WalletTopup::query()->create(['wallet_id' => $this->wallet($store)->id, 'store_id' => $store->id, 'code' => $code,
            'amount' => $amount, 'sender_name' => trim($sender), 'status' => 'pending', 'requested_by' => $userId]);
    }

    /** The owner saw the money in the bank. The amount he confirms is what is added. */
    public function confirmTopup(WalletTopup $topup, float $amount, ?int $by): WalletTopup
    {
        return DB::transaction(function () use ($topup, $amount, $by): WalletTopup {
            $t = WalletTopup::query()->lockForUpdate()->findOrFail($topup->id);
            abort_unless($t->status === 'pending', 409, 'هذا الإيداع تقرر من قبل.');
            $wallet = Wallet::query()->lockForUpdate()->findOrFail($t->wallet_id);
            $tx = $this->financial->credit($wallet, $amount, 'deposit_transfer', 'إيداع بتحويل بنكي '.$t->code, $t, $by);
            $this->addDeposit($wallet->id, $amount);
            $t->update(['status' => 'confirmed', 'amount' => $amount, 'wallet_transaction_id' => $tx->id, 'reviewed_by' => $by, 'reviewed_at' => now()]);

            return $t;
        });
    }

    public function rejectTopup(WalletTopup $topup, string $note, ?int $by): WalletTopup
    {
        return DB::transaction(function () use ($topup, $note, $by): WalletTopup {
            $t = WalletTopup::query()->lockForUpdate()->findOrFail($topup->id);
            abort_unless($t->status === 'pending', 409, 'هذا الإيداع تقرر من قبل.');
            $t->update(['status' => 'rejected', 'note' => $note, 'reviewed_by' => $by, 'reviewed_at' => now()]);

            return $t;
        });
    }

    /** Takes the ride's price. Must run inside the transaction that creates the ride. Returns the part taken from the deposit. */
    public function pay(Wallet $wallet, float $cost, string $description, object $source, ?int $by): float
    {
        $w = Wallet::query()->lockForUpdate()->findOrFail($wallet->id);
        if ($w->is_frozen) {
            throw ValidationException::withMessages(['wallet' => ['محفظتك موقوفة مؤقتاً. تواصل مع الدعم.']]);
        }
        $parts = self::parts($w);
        if ($cost > $parts['total']) {
            throw ValidationException::withMessages(['wallet' => ['رصيد محفظتك '.CashierCreditService::money($parts['total']).' ر.س، وسعر المندوب '
                .CashierCreditService::money($cost).' ر.س. اشحن محفظتك أول.']]);
        }
        $fromDeposit = min($cost, $parts['deposit']);
        $this->financial->debitForService($w, $cost, 'courier_ride', $description, $source, $by);
        Wallet::query()->whereKey($w->id)->update(['deposit_balance' => round($parts['deposit'] - $fromDeposit, 2)]);

        return $fromDeposit;
    }

    /** A cancelled ride goes back to where it came from, once. */
    public function refund(CashierCourierJob $job, ?int $by): void
    {
        DB::transaction(function () use ($job, $by): void {
            $j = CashierCourierJob::query()->with('order')->lockForUpdate()->findOrFail($job->id);
            if ($j->refunded_at !== null || (float) $j->cost <= 0) {
                return;
            }
            $wallet = Wallet::query()->lockForUpdate()->findOrFail($j->wallet_id);
            $this->financial->refundForService($wallet, (float) $j->cost, 'courier_refund', 'استرجاع المندوب للطلب '.$j->order?->number, $j, $by);
            $this->addDeposit($wallet->id, (float) $j->from_deposit);
            $j->update(['refunded_at' => now()]);
        });
    }

    public function topupRow(WalletTopup $t): array
    {
        return ['id' => $t->id, 'code' => $t->code, 'amount' => (float) $t->amount, 'sender_name' => $t->sender_name, 'status' => $t->status,
            'status_label' => ['pending' => 'ينتظر التأكيد', 'confirmed' => 'وصل', 'rejected' => 'ما وصل'][$t->status] ?? $t->status,
            'note' => $t->note, 'at' => $t->created_at?->toISOString()];
    }

    private function addDeposit(int $walletId, float $amount): void
    {
        $w = Wallet::query()->lockForUpdate()->findOrFail($walletId);
        $w->forceFill(['deposit_balance' => max(0, min(round((float) $w->deposit_balance + $amount, 2), (float) $w->available_balance))])->save();
    }
}
