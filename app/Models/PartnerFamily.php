<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A productive family that sells through one partner. Not a market family and never shown to Zad's market. */
class PartnerFamily extends Model
{
    protected $fillable = [
        'partner_account_id', 'partner_branch_id', 'partner_invite_id', 'owner_name', 'store_name', 'phone',
        'national_id', 'national_id_last4', 'fl_number', 'city', 'status', 'status_reason', 'pin_hash',
        'consent_at', 'consent_ip', 'approved_at', 'last_login_at', 'vat_number', 'tax_status',
    ];

    protected $hidden = ['national_id', 'pin_hash'];

    protected function casts(): array
    {
        return [
            'national_id' => 'encrypted',
            'consent_at' => 'datetime',
            'approved_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(PartnerAccount::class, 'partner_account_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(PartnerBranch::class, 'partner_branch_id');
    }
}
