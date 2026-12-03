<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerAgencySignature extends Model
{
    protected $fillable = [
        'partner_account_id', 'partner_family_id', 'partner_agency_template_id', 'version', 'contract_number',
        'title', 'body', 'partner_party', 'family_party', 'stamp', 'logo', 'signature', 'signed_at', 'ip',
        'status', 'revoked_at', 'revoke_reason',
    ];

    protected function casts(): array
    {
        return [
            'partner_party' => 'array', 'family_party' => 'array',
            'signed_at' => 'datetime', 'revoked_at' => 'datetime',
        ];
    }
}
