<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerInvite extends Model
{
    protected $fillable = ['partner_account_id', 'token_hash', 'token', 'status', 'joins_count', 'revoked_at'];

    protected $hidden = ['token', 'token_hash'];

    protected function casts(): array
    {
        return ['token' => 'encrypted', 'revoked_at' => 'datetime'];
    }
}
