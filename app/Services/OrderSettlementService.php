<?php

namespace App\Services;

use App\Models\CommissionRule;
use App\Models\Driver;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\OrderCommission;
use App\Models\OrderCouponUsage;
use App\Models\OrderSettlement;
use App\Models\OrderStatusHistory;
use App\Models\ProductiveFamily;
use App\Models\Wallet;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderSettlementService
{
    public function __construct(
        private readonly FinancialService $financial,
        private readonly LaunchAttributionService $launchAttribution,
    ) {
    }

    public function prepare(Order $order, ?int $userId = null): OrderSettlement
    {
        $settlement = DB::transaction(function () use ($order, $userId): OrderSettlement {
            $order = Order::query()
                ->with('store:id,productive_family_id')
                ->lockForUpdate()
                ->findOrFail($order->id);

            $this->assertNotProductionTestPayment((int) $order->id);
            app(OrderPreparationDecisionGuard::class)->assertSettlement($order);

            if (! in_array($order->status, Order::completedStatuses(), true)) {
                throw ValidationException::withMessages([
                    'status' => ['لا يمكن إنشاء تسوية قبل تسليم الطلب.'],
                ]);
            }

            $existing = OrderSettlement::query()
                ->where('order_id', $order->id)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $familyId = $order->store?->productive_family_id;

            // ZAD_COUPON_SETTLEMENT_FINAL
            // Commission bases stay original. Coupon contribution is deducted
            // afterwards from each party's net, according to the coupon snapshot.
            $couponUsage = OrderCouponUsage::query()
                ->where('order_id', $order->id)
                ->whereIn('status', ['applied', 'consumed'])
                ->latest('id')
                ->first();

            $couponSnapshot = (array) ($couponUsage?->coupon_snapshot ?? []);

            $zadSharePercent = max(
                0,
                min(100, (float) ($couponSnapshot['zadSharePercent'] ?? 100))
            );
            $familySharePercent = max(
                0,
                min(100, (float) ($couponSnapshot['familySharePercent'] ?? 0))
            );
            $driverSharePercent = max(
                0,
                min(100, (float) ($couponSnapshot['driverSharePercent'] ?? 0))
            );

                        // ZAD_SPONSORED_SETTLEMENT_ACCOUNTING_V1
            // Keep normal coupon discounts separate from platform sponsorship.
            $sponsoredFunding = DB::table('sponsored_order_fundings')
                ->where('order_id', $order->id)
                ->where('funding_source', 'zad_platform')
                ->where('status', 'committed')
                ->first();

            $sponsoredFundingTotal = $sponsoredFunding !== null
                ? round((float) $sponsoredFunding->funded_total, 2)
                : 0.0;

            if ($sponsoredFunding !== null) {
                $expectedFunding = round(
                    (float) $order->subtotal
                    + (float) $order->delivery_fee
                    + (float) $order->tax,
                    2
                );

                if (
                    $sponsoredFundingTotal <= 0
                    || abs($sponsoredFundingTotal - $expectedFunding) > 0.009
                    || (float) $order->discount !== 0.0
                ) {
                    throw ValidationException::withMessages([
                        'sponsorship' => ['مبلغ تمويل زاد لا يطابق قيمة الطلب.'],
                    ]);
                }
            }
            $customerDiscount = max(0, (float) $order->discount);

            $familyFundedDiscount = round(
                $customerDiscount * $familySharePercent / 100,
                2
            );

            $driverFundedDiscount = round(
                $customerDiscount * $driverSharePercent / 100,
                2
            );

            $zadFundedDiscount = round(
                max(
                    0,
                    $customerDiscount
                    - $familyFundedDiscount
                    - $driverFundedDiscount
                ),
                2
            );

            $zadFundedDiscount = round($zadFundedDiscount + $sponsoredFundingTotal, 2);

            $familyGross = max(round((float) $order->subtotal, 2), 0);
            $driverGross = max(round((float) $order->delivery_fee, 2), 0);

            $gate = app(\App\Services\App\PlatformOperationGate::class);
            // ZAD_PARTNER_STORE_COMMISSION: a partner's store is not a direct family. Its order carries the
            // partner's ZAD Sync rate frozen when it was placed; the direct families' rules never apply to it.
            $partnerTerms = \Illuminate\Support\Facades\Schema::hasTable('partner_order_terms')
                ? \App\Models\PartnerOrderTerm::query()->where('order_id', $order->id)->first()
                : null;
            if (! $gate->enabled('finance', 'commissionsEnabled', true)) {
                [$familyCommission, $familyRule] = [0.0, null];
            } elseif ($partnerTerms !== null) {
                $familyCommission = min(round((int) round($familyGross * 100) * (float) $partnerTerms->zad_rate / 100) / 100, $familyGross);
                $familyRule = null;
            } else {
                $defaultFamilyPct = $this->familyCommissionPercent($order, $familyId, $gate);
                [$familyCommission, $familyRule] = $this->commission(
                    $order,
                    'store',
                    $familyGross,
                    $defaultFamilyPct,
                );
            }

            [$driverCommission, $driverRule] = $this->commission(
                $order,
                'driver',
                $driverGross,
                (float) $this->setting('settlements.driver_commission_percentage', 0),
            );

            $familyNet = max(
                round(
                    $familyGross
                    - $familyCommission
                    - $familyFundedDiscount,
                    2
                ),
                0
            );

            $driverNet = max(
                round(
                    $driverGross
                    - $driverCommission
                    - $driverFundedDiscount,
                    2
                ),
                0
            );
            $delayHours = max((int) $this->setting('settlements.release_delay_hours', 24), 0);
            $releaseDueAt = ($order->delivered_at ?? now())->copy()->addHours($delayHours);

            $settlement = OrderSettlement::query()->create([
                'order_id' => $order->id,
                'store_id' => $order->store_id,
                'productive_family_id' => $familyId,
                'driver_id' => $order->driver_id,
                'currency' => 'SAR',
                'order_total' => round((float) $order->total, 2),
                'family_gross' => $familyGross,
                'family_commission' => $familyCommission,
                'family_net' => $familyNet,
                'driver_gross' => $driverGross,
                'driver_commission' => $driverCommission,
                'driver_net' => $driverNet,
                'platform_total' => round(
                    $familyCommission
                    + $driverCommission
                    - $zadFundedDiscount,
                    2
                ),
                'status' => OrderSettlement::STATUS_PENDING,
                'release_due_at' => $releaseDueAt,
                'calculation_snapshot' => [
                    'prepared_by' => $userId,
                    'coupon_discount' => $customerDiscount,
                    'zad_share_percent' => $zadSharePercent,
                    'family_share_percent' => $familySharePercent,
                    'driver_share_percent' => $driverSharePercent,
                    'zad_funded_discount' => $zadFundedDiscount,
                    'sponsored_funding_total' => $sponsoredFundingTotal,
                    'family_funded_discount' => $familyFundedDiscount,
                    'driver_funded_discount' => $driverFundedDiscount,
                    'prepared_at' => now()->toISOString(),
                    'family_rule_id' => $familyRule?->id,
                    'partner_terms' => $partnerTerms ? [
                        'model' => 'partner_store', 'partner_account_id' => $partnerTerms->partner_account_id,
                        'zad_rate' => (float) $partnerTerms->zad_rate, 'rate_source' => $partnerTerms->rate_source,
                        'basis' => $partnerTerms->basis, 'channel' => $partnerTerms->channel,
                    ] : null,
                    'driver_rule_id' => $driverRule?->id,
                    'family_base' => $familyGross,
                    'driver_base' => $driverGross,
                    'release_delay_hours' => $delayHours,
                ],
            ]);

            // ZAD_SPONSORSHIP_EXPENSE_LEDGER_V1
            // Internal sponsorship expense; not a cash payment.
            if ($sponsoredFundingTotal > 0) {
                \App\Models\FinancialLedgerEntry::query()->firstOrCreate(
                    [
                        'external_reference' => "ZAD-SPONSOR-{$order->id}",
                    ],
                    [
                        'entry_number' => 'LED-' . \Illuminate\Support\Str::upper(
                            \Illuminate\Support\Str::random(16)
                        ),
                        'entry_date' => today(),
                        'occurred_at' => now(),
                        'account_code' => 'sponsorship_expense',
                        'direction' => 'debit',
                        'status' => 'completed',
                        'amount' => $sponsoredFundingTotal,
                        'currency' => 'SAR',
                        'source_type' => $settlement->getMorphClass(),
                        'source_id' => $settlement->id,
                        'description' => 'ZAD sponsored order expense',
                        'metadata' => [
                            'order_id' => $order->id,
                            'funding_source' => 'zad_platform',
                            'cash_received' => 0,
                            'payment_provider' => null,
                        ],
                        'created_by' => $userId,
                    ]
                );
            }
            if ($familyId !== null && $familyNet > 0) {
                $familyWallet = $this->wallet(ProductiveFamily::class, (int) $familyId);
                $transaction = $this->financial->holdCredit(
                    $familyWallet,
                    $familyNet,
                    "SET-{$order->id}-FAMILY",
                    'order_settlement_family',
                    "مستحقات الأسرة للطلب {$order->number}",
                    $settlement,
                    $userId,
                );
                $settlement->family_wallet_transaction_id = $transaction->id;
            }

            if ($order->driver_id !== null && $driverNet > 0) {
                $driverWallet = $this->wallet(Driver::class, (int) $order->driver_id);
                $transaction = $this->financial->holdCredit(
                    $driverWallet,
                    $driverNet,
                    "SET-{$order->id}-DRIVER",
                    'order_settlement_driver',
                    "ربح رحلة الطلب {$order->number}",
                    $settlement,
                    $userId,
                );
                $settlement->driver_wallet_transaction_id = $transaction->id;
            }

            $settlement->save();

            $this->storeCommission(
                $order,
                $familyRule,
                'store',
                $order->store_id,
                $familyGross,
                $familyCommission,
            );

            $this->storeCommission(
                $order,
                $driverRule,
                'driver',
                $order->driver_id,
                $driverGross,
                $driverCommission,
            );

            return $settlement;
        });

        $this->launchAttribution->finalizeCreatorCommission(
            Order::query()->findOrFail($settlement->order_id)
        );

        if (
            $this->automaticReleaseEnabled() &&
            $settlement->status === OrderSettlement::STATUS_PENDING &&
            $settlement->release_due_at?->isPast()
        ) {
            return $this->release($settlement, $userId, true);
        }

        return $settlement->fresh();
    }

    public function release(
        OrderSettlement $settlement,
        ?int $userId = null,
        bool $force = false,
    ): OrderSettlement {
        return DB::transaction(function () use ($settlement, $userId, $force): OrderSettlement {
            $settlement = OrderSettlement::query()
                ->lockForUpdate()
                ->findOrFail($settlement->id);

            $this->assertNotProductionTestPayment((int) $settlement->order_id);
            $releaseOrder = Order::query()->findOrFail($settlement->order_id);
            app(OrderPreparationDecisionGuard::class)->assertSettlement($releaseOrder);

            if ($settlement->status === OrderSettlement::STATUS_RELEASED) {
                return $settlement;
            }

            if ($settlement->status === OrderSettlement::STATUS_REVERSED) {
                throw ValidationException::withMessages([
                    'settlement' => ['لا يمكن تحرير تسوية معكوسة.'],
                ]);
            }

            if ($settlement->status === OrderSettlement::STATUS_HELD && ! $force) {
                throw ValidationException::withMessages([
                    'settlement' => ['التسوية موقوفة وتحتاج قرارًا من الإدارة.'],
                ]);
            }

            if (! $force && $settlement->release_due_at?->isFuture()) {
                throw ValidationException::withMessages([
                    'settlement' => ['لم يحن موعد تحرير التسوية بعد.'],
                ]);
            }

            if ($settlement->family_wallet_transaction_id !== null) {
                $this->financial->releaseHeldCredit(
                    (int) $settlement->family_wallet_transaction_id,
                    $userId,
                );
            }

            if ($settlement->driver_wallet_transaction_id !== null) {
                $this->financial->releaseHeldCredit(
                    (int) $settlement->driver_wallet_transaction_id,
                    $userId,
                );
            }

            $releasedAt = now();
            $settlement->update([
                'status' => OrderSettlement::STATUS_RELEASED,
                'released_at' => $releasedAt,
                'released_by' => $userId,
                'hold_reason' => null,
            ]);

            OrderCommission::query()
                ->where('order_id', $settlement->order_id)
                ->update([
                    'status' => 'released',
                    'released_at' => $releasedAt,
                ]);

            $order = Order::query()->lockForUpdate()->find($settlement->order_id);

            if ($order !== null && $order->status === Order::STATUS_DELIVERED) {
                $order->update(['status' => Order::STATUS_COMPLETED]);

                OrderStatusHistory::query()->create([
                    'order_id' => $order->id,
                    'from_status' => Order::STATUS_DELIVERED,
                    'to_status' => Order::STATUS_COMPLETED,
                    'note' => 'اكتملت التسوية المالية للطلب.',
                    'changed_by' => $userId,
                ]);
            }

            return $settlement->fresh();
        });
    }

    /** «مندوب خارجي طوارئ»: an outside courier is paid outside the platform and has no wallet here. */
    public static function hasExternalCourier(int $orderId): bool
    {
        return \Illuminate\Support\Facades\Schema::hasColumn('custom_requests', 'external_driver')
            && DB::table('custom_requests')->where('order_id', $orderId)->whereNotNull('external_driver')->exists();
    }

    /** The courier's fee was worked out, but the order was finished without naming him: nobody was paid. */
    public static function missingCourier(OrderSettlement $settlement): bool
    {
        return $settlement->driver_id === null
            && $settlement->driver_wallet_transaction_id === null
            && (float) $settlement->driver_net > 0
            && $settlement->status !== OrderSettlement::STATUS_REVERSED
            && ! self::hasExternalCourier((int) $settlement->order_id);
    }

    /**
     * The owner names who delivered a finished order that had no courier on it. The fee already worked out goes
     * to his wallet once, in the settlement's own state (pending or released). No other amount changes.
     */
    public function attachCourier(OrderSettlement $settlement, Driver $driver, ?int $userId = null): OrderSettlement
    {
        return DB::transaction(function () use ($settlement, $driver, $userId): OrderSettlement {
            $settlement = OrderSettlement::query()->lockForUpdate()->findOrFail($settlement->id);
            $order = Order::query()->lockForUpdate()->findOrFail($settlement->order_id);
            $this->assertNotProductionTestPayment((int) $order->id);

            if (! self::missingCourier($settlement) || ($order->driver_id !== null && $order->driver_id !== $driver->id)) {
                throw ValidationException::withMessages([
                    'driver_id' => ['هذي التسوية لها مندوب أو ما فيها أجرة مندوب.'],
                ]);
            }

            $transaction = $this->financial->holdCredit(
                $this->wallet(Driver::class, $driver->id),
                (float) $settlement->driver_net,
                "SET-{$order->id}-DRIVER",
                'order_settlement_driver',
                "ربح رحلة الطلب {$order->number}",
                $settlement,
                $userId,
            );
            if ($settlement->status === OrderSettlement::STATUS_RELEASED) {
                $this->financial->releaseHeldCredit($transaction->id, $userId);
            }

            $settlement->update(['driver_id' => $driver->id, 'driver_wallet_transaction_id' => $transaction->id]);
            // Quietly: the order finished before, so nobody is notified of a new courier.
            $order->forceFill(['driver_id' => $driver->id])->saveQuietly();
            OrderCommission::query()->firstOrCreate(
                ['order_id' => $order->id, 'beneficiary_type' => 'driver', 'beneficiary_id' => $driver->id],
                [
                    'commission_rule_id' => data_get($settlement->calculation_snapshot, 'driver_rule_id'),
                    'base_amount' => $settlement->driver_gross,
                    'commission_amount' => $settlement->driver_commission,
                    'status' => $settlement->status === OrderSettlement::STATUS_RELEASED ? 'released' : 'pending',
                    'released_at' => $settlement->released_at,
                ],
            );
            OrderStatusHistory::query()->create([
                'order_id' => $order->id,
                'from_status' => $order->status,
                'to_status' => $order->status,
                'note' => "حددت الإدارة مندوب الطلب بعد التسليم: {$driver->name}. أجرته {$settlement->driver_net} ر.س راحت لمحفظته.",
                'changed_by' => $userId,
            ]);

            return $settlement->fresh(['driver:id,name,phone']);
        }, 3);
    }

    public function hold(OrderSettlement $settlement, string $reason): OrderSettlement
    {
        return DB::transaction(function () use ($settlement, $reason): OrderSettlement {
            $settlement = OrderSettlement::query()
                ->lockForUpdate()
                ->findOrFail($settlement->id);

            if ($settlement->status === OrderSettlement::STATUS_RELEASED) {
                throw ValidationException::withMessages([
                    'settlement' => ['لا يمكن إيقاف تسوية تم تحريرها.'],
                ]);
            }

            $settlement->update([
                'status' => OrderSettlement::STATUS_HELD,
                'hold_reason' => trim($reason),
            ]);

            return $settlement->fresh();
        });
    }

    public function automaticReleaseEnabled(): bool
    {
        return (bool) $this->setting('settlements.automatic_release_enabled', true);
    }

    private function wallet(string $ownerType, int $ownerId): Wallet
    {
        return Wallet::query()->firstOrCreate(
            [
                'owner_type' => $ownerType,
                'owner_id' => $ownerId,
                'currency' => 'SAR',
            ],
            [
                'available_balance' => 0,
                'pending_balance' => 0,
                'is_frozen' => false,
            ],
        );
    }

    /** @return array{0: float, 1: CommissionRule|null} */
    /**
     * The family's rate, most specific first: the rate frozen on the order, then the family's current
     * plan rate (orders placed before plan rates existed), then the control center's platform rate,
     * then the settlement setting. A plan rate is never overridden by the platform-wide value.
     */
    /** ZAD Sync's commission on this order as the settlement will take it, before the order is delivered. */
    public function expectedFamilyCommission(Order $order): float
    {
        $gate = app(\App\Services\App\PlatformOperationGate::class);
        if (! $gate->enabled('finance', 'commissionsEnabled', true)) {
            return 0.0;
        }

        return $this->commission($order, 'store', max(round((float) $order->subtotal, 2), 0),
            $this->familyCommissionPercent($order, $order->store?->productive_family_id, $gate))[0];
    }

    /** The platform-wide rate used when a family's plan has none. */
    public function defaultFamilyCommissionPercent(): float
    {
        return (float) app(\App\Services\App\PlatformOperationGate::class)->number('finance', 'platformCommissionPercent',
            (float) $this->setting('settlements.family_commission_percentage', 0));
    }

    private function familyCommissionPercent(Order $order, ?int $familyId, \App\Services\App\PlatformOperationGate $gate): float
    {
        if ($order->family_commission_percent !== null) {
            return (float) $order->family_commission_percent;
        }
        $planCode = $familyId ? app(\App\Services\App\FamilyStorefrontService::class)->currentGrant((int) $familyId)?->plan_code : null;
        $planPct = \App\Models\FamilyStorePlan::query()->where('code', $planCode ?? 'free')->value('commission_percent');
        if ($planPct !== null) {
            return (float) $planPct;
        }

        return $gate->number(
            'finance',
            'platformCommissionPercent',
            (float) $this->setting('settlements.family_commission_percentage', 0),
        );
    }

    private function commission(
        Order $order,
        string $beneficiaryType,
        float $base,
        float $fallbackPercentage,
    ): array {
        if ($base <= 0) {
            return [0.0, null];
        }

        $now = now();
        $rule = CommissionRule::query()
            ->where('beneficiary_type', $beneficiaryType)
            ->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>=', $now))
            ->where(fn ($query) => $query->whereNull('city_id')->orWhere('city_id', $order->city_id))
            ->where(fn ($query) => $query->whereNull('store_id')->orWhere('store_id', $order->store_id))
            ->where(fn ($query) => $query->whereNull('vehicle_type')->orWhere('vehicle_type', $order->assigned_vehicle_type))
            ->orderBy('priority')
            ->first();

        $amount = $rule === null
            ? $base * max(min($fallbackPercentage, 100), 0) / 100
            : ($rule->calculation_type === 'fixed'
                ? (float) $rule->value
                : $base * (float) $rule->value / 100);

        if ($rule?->minimum_amount !== null) {
            $amount = max($amount, (float) $rule->minimum_amount);
        }

        if ($rule?->maximum_amount !== null) {
            $amount = min($amount, (float) $rule->maximum_amount);
        }

        return [min(round(max($amount, 0), 2), $base), $rule];
    }

    private function storeCommission(
        Order $order,
        ?CommissionRule $rule,
        string $type,
        ?int $beneficiaryId,
        float $base,
        float $commission,
    ): void {
        if ($beneficiaryId === null) {
            return;
        }

        OrderCommission::query()->updateOrCreate(
            [
                'order_id' => $order->id,
                'beneficiary_type' => $type,
                'beneficiary_id' => $beneficiaryId,
            ],
            [
                'commission_rule_id' => $rule?->id,
                'base_amount' => $base,
                'commission_amount' => $commission,
                'status' => 'pending',
                'released_at' => null,
            ],
        );
    }

    private function setting(string $key, mixed $fallback): mixed
    {
        $raw = DB::table('app_settings')->where('key', $key)->value('value');

        if ($raw === null) {
            return $fallback;
        }

        if (is_string($raw)) {
            $decoded = json_decode($raw, true);

            return json_last_error() === JSON_ERROR_NONE ? $decoded : $raw;
        }

        return $raw;
    }
    /** Prevent historical prelaunch test orders from becoming real payouts. */
    private function assertNotProductionTestPayment(int $orderId): void
    {
        if (! app()->environment('production')) {
            return;
        }

        if (PaymentAttempt::query()
            ->where('order_id', $orderId)
            ->whereIn('gateway', ['local_test', 'moyasar_sandbox'])
            ->where('status', 'paid')
            ->exists()
        ) {
            throw ValidationException::withMessages([
                'payment' => ['هذه عملية اختبار ولا يمكن إصدار تسوية مالية حقيقية لها.'],
            ]);
        }
    }

}
