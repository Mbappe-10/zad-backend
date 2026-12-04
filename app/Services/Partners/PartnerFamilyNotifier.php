<?php

namespace App\Services\Partners;

use App\Models\PartnerFamily;
use App\Models\PartnerFamilyNotification;

/** In-portal notifications for a partner's family. Never throws: a failed note never breaks the action. */
class PartnerFamilyNotifier
{
    public function send(int|PartnerFamily $family, string $type, string $title, ?string $body = null): void
    {
        try {
            PartnerFamilyNotification::query()->create([
                'partner_family_id' => $family instanceof PartnerFamily ? $family->id : $family,
                'type' => $type, 'title' => mb_substr($title, 0, 120), 'body' => $body ? mb_substr($body, 0, 400) : null,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** @param iterable<int> $familyIds */
    public function sendMany(iterable $familyIds, string $type, string $title, ?string $body = null): void
    {
        foreach ($familyIds as $id) {
            $this->send((int) $id, $type, $title, $body);
        }
    }
}
