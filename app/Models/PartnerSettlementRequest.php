<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerSettlementRequest extends Model
{
    public const OPEN = ['pending_review', 'awaiting_payment', 'paid_awaiting_ack'];

    protected $guarded = ['id'];

    protected $hidden = ['iban', 'signature', 'iban_certificate', 'payout_proof'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'signed_at' => 'datetime', 'reviewed_at' => 'datetime', 'completed_at' => 'datetime',
            'amount' => 'decimal:2', 'iban' => 'encrypted', 'cash_handover' => 'array', 'snapshot' => 'array',
            'iban_certificate' => 'encrypted', 'paid_at' => 'datetime', 'iban_certificate_reviewed_at' => 'datetime',
            'iban_certificate_deleted_at' => 'datetime', 'iban_certificate_match' => 'boolean', 'retention_hold' => 'boolean'];
    }

    protected static function booted(): void
    {
        // A completed withdrawal (signed receipt) is a financial record: never edited or deleted afterwards.
        static::updating(function (self $r): void {
            // Only the temporary IBAN certificate may still be erased, and a later statement may absorb the amount.
            $allowed = ['iban_certificate', 'iban_certificate_deleted_at', 'iban_certificate_delete_attempts', 'absorbed_settlement_id', 'updated_at'];
            if ($r->getOriginal('status') === 'completed' && array_diff(array_keys($r->getDirty()), $allowed) !== []) {
                throw new \RuntimeException('طلب السحب مكتمل ومقفل؛ ما يتعدل.');
            }
        });
        static::deleting(function (self $r): void {
            if ($r->status === 'completed' || $r->signed_at !== null) {
                throw new \RuntimeException('طلب السحب الموقّع ما ينحذف.');
            }
        });
    }
}
