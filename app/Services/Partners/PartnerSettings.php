<?php

namespace App\Services\Partners;

use App\Services\App\PlatformOperationGate;

/**
 * Owner-controlled partner settings (المالك ← مركز التحكم ← قسم «partners»). Defaults live here only.
 *
 * `financeV2Enabled` is the feature flag for the agency / collection / settlement / tax features of this
 * release. Off in production until the legal and accounting review approves it; on in local, testing and
 * staging so they can be tested. The owner can turn it on from the dashboard once approved.
 */
class PartnerSettings
{
    public const DEFAULTS = [
        'financeV2Enabled' => null, // null → by environment
        'reservationHoldMinutes' => 15,
        'payoutVerifyAboveSar' => 2000,
        'settlementRequestWaitDays' => 5,
        'taxRegistrationThreshold' => 375000,
        'taxVoluntaryThreshold' => 187500,
        'taxAlertPercent' => 80,
        'archiveTempDays' => 7,
        // How long a prepared archive ZIP stays downloadable before the file (never the records) is deleted.
        'archiveFileRetentionDays' => 183,
        'imageRetentionDays' => 30,
        'archiveReminderDays' => '1,5,9',
    ];

    public function __construct(private readonly PlatformOperationGate $gate) {}

    public function financeV2Enabled(): bool
    {
        $default = (bool) config('zad.partner_finance_v2_default', ! app()->environment('production'));

        return $this->gate->enabled('partners', 'financeV2Enabled', $default);
    }

    public function number(string $key): float
    {
        return $this->gate->number('partners', $key, (float) self::DEFAULTS[$key]);
    }

    /** @return int[] */
    public function reminderDays(): array
    {
        $raw = \App\Models\PlatformControl::cachedValues()['partners']['archiveReminderDays'] ?? self::DEFAULTS['archiveReminderDays'];

        return collect(explode(',', (string) $raw))->map(fn ($d) => (int) trim($d))->filter(fn ($d) => $d >= 1 && $d <= 28)->values()->all();
    }

    public function all(): array
    {
        $out = ['financeV2Enabled' => $this->financeV2Enabled(), 'archiveReminderDays' => implode(',', $this->reminderDays())];
        foreach (self::DEFAULTS as $k => $v) {
            if (! array_key_exists($k, $out)) {
                $out[$k] = $this->number($k);
            }
        }

        return $out;
    }
}
