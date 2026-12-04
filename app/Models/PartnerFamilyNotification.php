<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerFamilyNotification extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'signed_at' => 'datetime', 'amount' => 'decimal:2'];
    }
}
