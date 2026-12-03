<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerAgencyTemplate extends Model
{
    protected $fillable = ['partner_account_id', 'version', 'title', 'body', 'partner_party', 'stamp', 'logo', 'status', 'published_at'];

    protected function casts(): array
    {
        return ['partner_party' => 'array', 'published_at' => 'datetime'];
    }
}
