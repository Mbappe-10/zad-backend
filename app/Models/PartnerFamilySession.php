<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerFamilySession extends Model
{
    protected $fillable = ['partner_family_id', 'token_hash', 'expires_at', 'last_used_at', 'revoked_at', 'ip', 'user_agent'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'last_used_at' => 'datetime', 'revoked_at' => 'datetime'];
    }
}
