<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerFamilyAudit extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['partner_account_id', 'partner_family_id', 'actor', 'actor_id', 'action', 'changes', 'reason', 'ip'];

    protected function casts(): array
    {
        return ['changes' => 'array'];
    }
}
