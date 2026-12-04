<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerSaleItem extends Model
{
    protected $guarded = ['id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2', 'line_total' => 'decimal:2', 'commission_rate' => 'decimal:2',
            'commission_amount' => 'decimal:2', 'family_amount' => 'decimal:2',
        ];
    }
}
