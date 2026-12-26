<?php

namespace App\Services\Marketers;

use App\Jobs\Notifications\SendOrderAlertPushJob;
use App\Models\InAppNotification;
use App\Models\Marketer;
use App\Models\NotificationDeviceToken;
use App\Services\App\PlatformOperationGate;
use Throwable;

/** One stored note per event, then a push to the marketer's phones. */
class MarketerNotifier
{
    public function event(Marketer $marketer, string $key, string $title, string $body): bool
    {
        try {
            $note = InAppNotification::query()->firstOrCreate(
                ['idempotency_key' => hash('sha256', "marketer|{$marketer->id}|{$key}")],
                ['user_id' => $marketer->user_id, 'type' => 'transactional', 'title' => $title, 'body' => $body,
                    'action_url' => '/marketer', 'data' => ['marketer' => $key]],
            );
            if (! $note->wasRecentlyCreated) {
                return false;
            }
            if (app(PlatformOperationGate::class)->enabled('services', 'firebaseEnabled', true)) {
                NotificationDeviceToken::query()->where('user_id', $marketer->user_id)->whereNull('revoked_at')
                    ->where('permission_granted', true)->where('push_enabled', true)->pluck('id')
                    ->each(fn ($deviceId) => SendOrderAlertPushJob::dispatch((int) $note->id, (int) $deviceId));
            }

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }
}
