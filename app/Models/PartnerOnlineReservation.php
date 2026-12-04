<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerOnlineReservation extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['unit_price' => 'decimal:2', 'commission_rate' => 'decimal:2', 'zad_rate' => 'decimal:2'];
    }
}
