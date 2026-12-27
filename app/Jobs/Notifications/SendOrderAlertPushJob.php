<?php

namespace App\Jobs\Notifications;

use App\Exceptions\FcmSendException;
use App\Exceptions\NotificationProviderBlockedException;
use App\Models\InAppNotification;
use App\Models\NotificationCampaign;
use App\Models\NotificationDeviceToken;
use App\Services\Notifications\FcmClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Pushes one stored order alert to one phone. No campaign: order alerts are system events, never marketing. */
class SendOrderAlertPushJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [20, 60];

    public function __construct(public int $notificationId, public int $deviceId)
    {
        $this->onQueue((string) config('notifications.queue', 'notifications'));
    }

    public function handle(FcmClient $fcm): void
    {
        $note = InAppNotification::query()->find($this->notificationId);
        $device = NotificationDeviceToken::query()->find($this->deviceId);
        // The phone may have signed out or changed owner since the alert was queued.
        if (! $note || ! $device || ! $device->isEligibleFor($this->type()) || ! $this->belongsTo($note, $device)) {
            return;
        }

        $message = new NotificationCampaign();
        $message->forceFill([
            'type' => $this->type(), 'title' => $note->title, 'body' => $note->body,
            'action_url' => $note->action_url, 'data' => $note->data,
        ]);

        try {
            $fcm->send($device, $message, (int) $note->id);
        } catch (NotificationProviderBlockedException) {
            return; // push is switched off: the alert is still in «إشعاراتي»
        } catch (FcmSendException $exception) {
            if ($exception->invalidToken) {
                $device->forceFill(['token_ciphertext' => null, 'permission_granted' => false, 'push_enabled' => false, 'revoked_at' => now()])->save();

                return;
            }
            if ($exception->retryable) {
                throw $exception;
            }
            report($exception);
        }
    }

    protected function type(): string
    {
        return 'transactional';
    }

    protected function belongsTo(InAppNotification $note, NotificationDeviceToken $device): bool
    {
        return $note->user_id !== null && (int) $device->user_id === (int) $note->user_id;
    }
}
