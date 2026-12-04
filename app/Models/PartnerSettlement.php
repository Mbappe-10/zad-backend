<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerSettlement extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'families' => 'array', 'period_from' => 'date', 'period_to' => 'date',
            'sales_total' => 'decimal:2', 'commission_total' => 'decimal:2', 'family_total' => 'decimal:2',
            'approved_at' => 'datetime', 'cancelled_at' => 'datetime',
        ];
    }
}
