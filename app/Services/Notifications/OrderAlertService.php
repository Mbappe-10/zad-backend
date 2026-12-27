<?php

namespace App\Services\Notifications;

use App\Jobs\Notifications\SendOrderAlertPushJob;
use App\Models\AppProfile;
use App\Models\Driver;
use App\Models\InAppNotification;
use App\Models\NotificationDeviceToken;
use App\Models\Order;
use App\Models\User;
use App\Services\App\PlatformOperationGate;
use App\Services\DriverTaskOfferService;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Order alerts: a paid order reaches the family's phone at once, then one reminder, then the owner.
 * A ready order reaches the couriers the same way. Every alert is sent once (idempotency key) and only
 * reads the order. Partner stores are left alone: they have their own system.
 */
class OrderAlertService
{
    public const REMIND_AFTER_MINUTES = 10;

    public const OWNER_AFTER_MINUTES = 20;

    /** Older orders never ring: a deploy or an outage must not wake everyone for last week's orders. */
    public const MAX_AGE_HOURS = 12;

    /** Called when an order is saved and every minute by orders:alerts. Never throws. */
    public function handle(Order $order): void
    {
        try {
            if (! $order->isPaidAndContactVerified() || $this->isPartnerOrder($order)) {
                return;
            }
            if ($this->waitsForFamily($order)) {
                $this->alertFamily($order);
            } elseif ((string) $order->status === Order::STATUS_READY || $order->driver_id !== null) {
                $this->alertDrivers($order);
            }
        } catch (Throwable $exception) {
            report($exception); // an alert never blocks a payment or an order update
        }
    }

    /** Scheduled orders wait for the family's answer on the date; the others wait to be accepted. */
    public function waitsForFamily(Order $order): bool
    {
        if ((string) $order->status !== Order::STATUS_PENDING) {
            return false;
        }
        $schedule = $order->schedule;
        if (app(\App\Services\OrderPreparationDecisionGuard::class)->hasBlockingOperation($order)) {
            return false; // the family already answered: it apologised
        }

        return $schedule === null || $schedule->family_status === 'pending';
    }

    private function alertFamily(Order $order): void
    {
        $first = $this->firstAlertAt($order, 'family-new');
        $users = AppProfile::query()
            ->where('productive_family_id', $order->store?->productive_family_id ?? 0)
            ->whereNotNull('user_id')->pluck('user_id');
        $when = $order->schedule?->delivery_at;
        $when = $when === null ? null : \Carbon\Carbon::parse($when)->timezone('Asia/Riyadh')->format('Y/m/d H:i');

        if ($first === null) {
            foreach ($users as $userId) {
                $this->notify((int) $userId, $order, 'family-new', 'عندك طلب جديد مدفوع 🔔', $when === null
                    ? "الطلب {$order->number} مدفوع وينتظرك. افتح التطبيق الآن واقبل الطلب."
                    : "الطلب {$order->number} مدفوع، وموعده {$when}. افتح التطبيق الآن، تأكد من الموعد، واقبل الجدولة.",
                    '/family/orders');
            }
            // A store without an app account still reaches the owner after the usual wait.
            if ($users->isEmpty()) {
                $this->alertOwner($order, 'family-none', "الطلب {$order->number} مدفوع، والمتجر ما له حساب يستقبل الإشعار. تواصل معه.");
            }

            return;
        }

        $waited = $first->diffInMinutes(now());
        if ($waited >= self::REMIND_AFTER_MINUTES) {
            foreach ($users as $userId) {
                $this->notify((int) $userId, $order, 'family-remind', 'العميل ينتظر قبولك ⏰', $when === null
                    ? "الطلب {$order->number} للحين ما انقبل. افتح التطبيق واقبله، أو اعتذر عنه."
                    : "الطلب {$order->number} للحين ما تأكد موعده ({$when}). افتح التطبيق وأكد الموعد.",
                    '/family/orders');
            }
        }
        if ($waited >= self::OWNER_AFTER_MINUTES) {
            $store = $order->store?->name_ar ?: 'المتجر';
            $this->alertOwner($order, 'family-late', "{$store} ما رد على الطلب {$order->number} من ".self::OWNER_AFTER_MINUTES.' دقيقة. تواصل معهم.');
        }
    }

    /** The family cannot cook a paid order: the customer hears it at once and the owner follows up. */
    public function familyApologised(Order $order, string $reason, ?int $stamp = null): void
    {
        try {
            if (filled($order->guest_session_id)) {
                InAppNotification::query()->firstOrCreate(
                    ['idempotency_key' => $this->key($order, 'customer-apology-'.$stamp, 0)],
                    ['guest_session_id' => $order->guest_session_id, 'type' => 'transactional', 'title' => 'اعتذرت الأسرة عن طلبك',
                        'body' => "الأسرة ما تقدر تنفذ الطلب {$order->number}: {$reason}. نراجع طلبك ونتواصل معك.",
                        'action_url' => "/orders/{$order->id}", 'data' => ['order_id' => $order->id]],
                );
            }
            $this->alertOwner($order, 'family-apology-'.$stamp, $this->storeName($order)." اعتذر عن الطلب {$order->number}: {$reason}. راجع الطلب والمبلغ من صفحة الطلبات.");
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** The family declined the chosen time of a paid order. The customer is told by the caller. */
    public function familyDeclinedTime(Order $order, string $reason): void
    {
        try {
            if ($order->isPaidOrSponsoredFunded()) {
                $this->alertOwner($order, 'family-declined-time', $this->storeName($order)." اعتذر عن موعد الطلب {$order->number}: {$reason}. تواصل مع العميل أو رجّع مبلغه.");
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function storeName(Order $order): string
    {
        return $order->store?->name_ar ?: 'المتجر';
    }

    private function alertDrivers(Order $order): void
    {
        if ($order->driver_id !== null) {
            if (in_array((string) $order->status, [Order::STATUS_READY, Order::STATUS_ASSIGNED], true)) {
                $userId = Driver::query()->whereKey($order->driver_id)->value('user_id')
                    ?? AppProfile::query()->where('driver_id', $order->driver_id)->value('user_id');
                if ($userId !== null) {
                    $this->notify((int) $userId, $order, 'driver-assigned-'.$order->driver_id, 'عندك مهمة توصيل 🛵',
                        "الطلب {$order->number} صار عندك. افتح التطبيق وشوف تفاصيل الاستلام.", '/driver/orders');
                }
            }

            return;
        }

        $first = $this->firstAlertAt($order, 'driver-ready');
        if ($first === null) {
            foreach (app(DriverTaskOfferService::class)->eligibleUserIds($order) as $userId) {
                $this->notify($userId, $order, 'driver-ready', 'طلب جاهز للتوصيل 🛵',
                    "الطلب {$order->number} جاهز. افتح التطبيق واقبله قبل غيرك.", '/driver/orders');
            }
        }
        $readySince = $order->ready_at ?? $first;
        if ($readySince !== null && $readySince->diffInMinutes(now()) >= self::REMIND_AFTER_MINUTES) {
            $this->alertOwner($order, 'driver-late', "الطلب {$order->number} جاهز من ".self::REMIND_AFTER_MINUTES.' دقايق وما له مندوب. أسند مندوب من صفحة الطلبات.');
        }
    }

    private function alertOwner(Order $order, string $kind, string $body): void
    {
        foreach (User::query()->where('is_platform_owner', true)->pluck('id') as $ownerId) {
            $this->notify((int) $ownerId, $order, $kind, 'طلب يحتاج متابعتك', $body, '/notifications');
        }
    }

    private function notify(int $userId, Order $order, string $kind, string $title, string $body, string $url): void
    {
        $note = InAppNotification::query()->firstOrCreate(
            ['idempotency_key' => $this->key($order, $kind, $userId)],
            ['user_id' => $userId, 'type' => 'transactional', 'title' => $title, 'body' => $body,
                'action_url' => $url, 'data' => ['order_id' => $order->id, 'alert' => $kind.':'.$order->id]],
        );
        if (! $note->wasRecentlyCreated || ! app(PlatformOperationGate::class)->enabled('services', 'firebaseEnabled', true)) {
            return;
        }
        NotificationDeviceToken::query()->where('user_id', $userId)->whereNull('revoked_at')
            ->where('permission_granted', true)->where('push_enabled', true)->pluck('id')
            ->each(fn ($deviceId) => SendOrderAlertPushJob::dispatch((int) $note->id, (int) $deviceId));
    }

    private function firstAlertAt(Order $order, string $kind): ?\Illuminate\Support\Carbon
    {
        return InAppNotification::query()->where('type', 'transactional')
            ->where('data->alert', $kind.':'.$order->id)
            ->orderBy('id')->first()?->created_at;
    }

    private function key(Order $order, string $kind, int $userId): string
    {
        return hash('sha256', "order-alert|{$order->id}|{$kind}|{$userId}");
    }

    private function isPartnerOrder(Order $order): bool
    {
        return Schema::hasTable('partner_order_terms')
            && \Illuminate\Support\Facades\DB::table('partner_order_terms')->where('order_id', $order->id)->exists();
    }
}
