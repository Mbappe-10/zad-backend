<?php

namespace App\Services;

use App\Models\DeliveryAssignment;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeliveryOperationsService
{
    public function __construct(
        private readonly OrderSettlementService $settlements,
        private readonly DeliveryVerificationService $verifications,
    ) {
    }

    // ZAD_DELIVERY_OTP_V1

    private const TRANSITIONS = [
        'pending' => ['accepted', 'cancelled'],
        'accepted' => ['preparing', 'ready', 'cancelled'],
        'preparing' => ['ready', 'cancelled'],
        'ready' => ['assigned', 'picked_up', 'cancelled'],
        'assigned' => ['picked_up', 'cancelled'],
        'picked_up' => ['delivering', 'cancelled'],
        'delivering' => ['delivered', 'cancelled'],
        'delivered' => [],
        'cancelled' => [],
    ];

    public function transition(
        Order $order,
        string $status,
        ?string $note,
        ?int $userId,
    ): Order {
        return DB::transaction(function () use (
            $order,
            $status,
            $note,
            $userId,
        ): Order {
            /*
             * إعادة قراءة الطلب مع قفله مؤقتًا، لمنع تنفيذ عمليتين
             * مختلفتين على الطلب في اللحظة نفسها.
             */
            $order = Order::query()
                ->lockForUpdate()
                ->findOrFail($order->getKey());

            $from = $order->status;

            /*
             * في شاشة الأسرة المنتجة تتم عمليتان في ضغطة واحدة:
             *
             * pending → accepted → preparing
             * أو
             * pending → accepted → ready
             *
             * لذلك ننفذ القبول والحالة المختارة داخل معاملة واحدة.
             */
            $acceptAndContinue =
                $from === 'pending' &&
                in_array($status, [
                    Order::STATUS_PREPARING,
                    Order::STATUS_READY,
                ], true);

            $allowed = self::TRANSITIONS[$from] ?? [];

            if (
                ! $acceptAndContinue &&
                ! in_array($status, $allowed, true)
            ) {
                throw ValidationException::withMessages([
                    'status' => [
                        'الانتقال بين حالتي الطلب غير مسموح.',
                    ],
                ]);
            }

            // A paid ride needs its courier before pickup; otherwise his fee is settled to nobody.
            if (
                $status === Order::STATUS_PICKED_UP &&
                $order->driver_id === null &&
                (float) $order->delivery_fee > 0 &&
                ! OrderSettlementService::hasExternalCourier((int) $order->id)
            ) {
                throw ValidationException::withMessages([
                    'status' => ['حدد المندوب واضغط «إسناد» قبل «تم الاستلام»، عشان أجرته تروح لمحفظته.'],
                ]);
            }

            $now = now();

            $updates = [
                'status' => $status,
            ];

            /*
             * عند الانتقال من طلب جديد مباشرة إلى التجهيز أو الجاهزية،
             * نسجل وقت قبول الأسرة المنتجة للطلب.
             */
            if ($acceptAndContinue) {
                $updates['accepted_at'] = $order->accepted_at ?? $now;
            }

            $column = match ($status) {
                Order::STATUS_ACCEPTED => 'accepted_at',
                Order::STATUS_PREPARING => 'preparing_at',
                Order::STATUS_READY => 'ready_at',
                Order::STATUS_PICKED_UP => 'picked_up_at',
                Order::STATUS_DELIVERED => 'delivered_at',
                Order::STATUS_CANCELLED => 'cancelled_at',
                default => null,
            };

            if ($column !== null) {
                $updates[$column] = $now;
            }

            $order->update($updates);

            /*
             * حفظ سجل دقيق للانتقال المركب:
             * أولًا قبول الطلب، ثم تحديد حالة تنفيذه.
             */
            if ($acceptAndContinue) {
                OrderStatusHistory::query()->create([
                    'order_id' => $order->id,
                    'from_status' => $from,
                    'to_status' => Order::STATUS_ACCEPTED,
                    'note' => 'تم قبول الطلب من الأسرة المنتجة.',
                    'changed_by' => $userId,
                ]);

                OrderStatusHistory::query()->create([
                    'order_id' => $order->id,
                    'from_status' => Order::STATUS_ACCEPTED,
                    'to_status' => $status,
                    'note' => $note,
                    'changed_by' => $userId,
                ]);
            } else {
                OrderStatusHistory::query()->create([
                    'order_id' => $order->id,
                    'from_status' => $from,
                    'to_status' => $status,
                    'note' => $note,
                    'changed_by' => $userId,
                ]);
            }

            /*
             * تقليل عدد الطلبات النشطة للمندوب عند إنهاء
             * الطلب أو إلغائه.
             */
            if (
                in_array($status, [
                    Order::STATUS_DELIVERED,
                    Order::STATUS_CANCELLED,
                ], true) &&
                $order->driver_id
            ) {
                Driver::query()
                    ->whereKey($order->driver_id)
                    ->where('active_orders_count', '>', 0)
                    ->decrement('active_orders_count');
            }

            if ($status === Order::STATUS_DELIVERING) {
                $this->verifications->issue($order);
            }
            if ($status === Order::STATUS_DELIVERED) {
                $this->settlements->prepare($order, $userId);
            }

            return $order->fresh();
        });
    }

    public function assign(
        Order $order,
        Driver $driver,
        ?int $userId,
        bool $force = false,
    ): DeliveryAssignment {
        if (! $force) {
            if (
                ! $driver->is_online ||
                ! in_array($driver->status, [
                    'active',
                    'approved',
                ], true)
            ) {
                throw ValidationException::withMessages([
                    'driver_id' => [
                        'المندوب غير متاح حاليًا.',
                    ],
                ]);
            }

            if (
                $order->city_id &&
                $driver->city_id &&
                $order->city_id !== $driver->city_id
            ) {
                throw ValidationException::withMessages([
                    'driver_id' => [
                        'المندوب خارج مدينة الطلب.',
                    ],
                ]);
            }
        }

        return DB::transaction(function () use (
            $order,
            $driver,
            $userId,
        ): DeliveryAssignment {
            // Serialize all task ownership changes at the order row.
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $fromStatus = $order->status;

            if (
                $fromStatus !== Order::STATUS_READY &&
                ! ($fromStatus === Order::STATUS_ASSIGNED && $order->driver_id !== null)
            ) {
                throw ValidationException::withMessages([
                    'order' => ['يجب أن يكون الطلب جاهزًا قبل إسناده إلى مندوب.'],
                ]);
            }

            if (
                $order->driver_id &&
                $order->driver_id !== $driver->id
            ) {
                Driver::query()
                    ->whereKey($order->driver_id)
                    ->where('active_orders_count', '>', 0)
                    ->decrement('active_orders_count');
            }

            DeliveryAssignment::query()
                ->where('order_id', $order->id)
                ->whereIn('status', [
                    'offered',
                    'accepted',
                ])
                ->update([
                    'status' => 'reassigned',
                    'responded_at' => now(),
                ]);

            $assignment = DeliveryAssignment::query()->create([
                'order_id' => $order->id,
                'driver_id' => $driver->id,
                'status' => 'accepted',
                'score' => 0,
                'offered_at' => now(),
                'responded_at' => now(),
                'assigned_by' => $userId,
            ]);

            $nextStatus = $fromStatus === Order::STATUS_READY
                ? Order::STATUS_ASSIGNED
                : $fromStatus;

            $orderUpdates = [
                'driver_id' => $driver->id,
                'status' => $nextStatus,
            ];

            /*
             * نحفظ نسخة موقع الأسرة داخل الطلب وقت الإسناد. تغيير موقع
             * المتجر لاحقًا لا يغيّر موقع استلام طلب جارٍ بالفعل.
             */
            if (
                $order->pickup_latitude === null ||
                $order->pickup_longitude === null
            ) {
                $store = $order->store()->first();

                if (
                    $store !== null &&
                    $store->pickup_latitude !== null &&
                    $store->pickup_longitude !== null
                ) {
                    $orderUpdates['pickup_address'] = $store->pickup_address;
                    $orderUpdates['pickup_latitude'] = $store->pickup_latitude;
                    $orderUpdates['pickup_longitude'] = $store->pickup_longitude;
                }
            }

            $order->update($orderUpdates);

            if ($order->wasChanged('driver_id')) {
                $driver->increment('active_orders_count');
            }

            OrderStatusHistory::query()->create([
                'order_id' => $order->id,
                'from_status' => $fromStatus,
                'to_status' => $nextStatus,
                'note' => 'تم إسناد الطلب إلى المندوب '.$driver->name,
                'changed_by' => $userId,
            ]);

            return $assignment;
        });
    }

    /**
     * When a paid READY order is offered to drivers, the implicit family
     * call stays disabled. Only an explicit admin operation can rescue it.
     * The order lock prevents overwriting a driver who just accepted.
     */
    public function autoAssign(
        Order $order,
        ?int $userId,
        bool $operationsRescue = false,
        ?string $vehicleType = null,
    ): DeliveryAssignment {
        if (DriverTaskOfferService::enabledForOrder($order) && ! $operationsRescue) {
            throw ValidationException::withMessages([
                'driver_id' => ['الطلب جاهز، وجارٍ عرض المهمة على المندوبين المتاحين.'],
            ]);
        }

        return DB::transaction(function () use ($order, $userId, $operationsRescue, $vehicleType): DeliveryAssignment {
            if ($operationsRescue) {
                // Both courier ACCEPT and this action lock the same order row.
                $order = Order::query()->lockForUpdate()->findOrFail($order->id);
                if ($order->driver_id !== null ||
                    (string) $order->status !== Order::STATUS_READY ||
                    ! $order->isPaidAndContactVerified()) {
                    throw ValidationException::withMessages([
                        'order' => ['لا يمكن إسناد هذا الطلب: ربما قبله مندوب أو تغيرت حالته. قم بالتحديث.'],
                    ]);
                }
            }

            $driver = Driver::query()
                ->whereIn('status', ['active', 'approved'])
                ->where('is_online', true)
                ->when($order->city_id, fn ($query) => $query->where('city_id', $order->city_id))
                ->when($vehicleType !== null && trim($vehicleType) !== '',
                    fn ($query) => $query->where('vehicle_type', trim($vehicleType)))
                ->orderBy('active_orders_count')
                ->orderByDesc('rating')
                ->first();

            if ($driver === null) {
                throw ValidationException::withMessages([
                    'driver_id' => ['لا يوجد مندوب متاح مطابق للمدينة ونوع المركبة المختار.'],
                ]);
            }

            return $this->assign($order, $driver, $userId);
        }, 3);
    }
}
