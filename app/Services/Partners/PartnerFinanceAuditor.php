<?php

namespace App\Services\Partners;

use App\Models\PartnerFinanceAudit;

/** Writes the partner's finance audit log (rates, returns, settlement steps, payouts). */
class PartnerFinanceAuditor
{
    public function log(int $partnerId, string $action, array $actor, ?string $refType = null, ?int $refId = null,
        ?array $before = null, ?array $after = null, ?string $reason = null, ?string $ip = null): void
    {
        PartnerFinanceAudit::query()->create([
            'partner_account_id' => $partnerId, 'action' => $action,
            'actor_type' => $actor['type'] ?? 'system', 'actor_id' => $actor['id'] ?? null, 'actor_name' => $actor['name'] ?? null,
            'ref_type' => $refType, 'ref_id' => $refId, 'before' => $before, 'after' => $after,
            'reason' => $reason, 'ip' => $ip,
        ]);
    }
}
