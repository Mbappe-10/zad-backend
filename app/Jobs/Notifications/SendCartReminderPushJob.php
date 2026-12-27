<?php

namespace App\Jobs\Notifications;

use App\Models\InAppNotification;
use App\Models\NotificationDeviceToken;

/** The same push as an order alert, but marketing: only to phones that said yes to offers, guests included. */
class SendCartReminderPushJob extends SendOrderAlertPushJob
{
    protected function type(): string
    {
        return 'marketing';
    }

    protected function belongsTo(InAppNotification $note, NotificationDeviceToken $device): bool
    {
        return $note->user_id !== null
            ? (int) $device->user_id === (int) $note->user_id
            : $note->guest_session_id !== null && $device->guest_session_id === $note->guest_session_id;
    }
}
