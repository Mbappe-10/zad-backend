<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerSettlementRequest extends Model
{
    public const OPEN = ['pending_review', 'awaiting_payment', 'paid_awaiting_ack'];

    protected $guarded = ['id'];

    protected $hidden = ['iban', 'signature'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'signed_at' => 'datetime', 'reviewed_at' => 'datetime', 'completed_at' => 'datetime',
            'amount' => 'decimal:2', 'iban' => 'encrypted', 'cash_handover' => 'array'];
    }

    protected static function booted(): void
    {
        // A completed withdrawal (signed receipt) is a financial record: never edited or deleted afterwards.
        static::updating(function (self $r): void {
            if ($r->getOriginal('status') === 'completed') {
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
