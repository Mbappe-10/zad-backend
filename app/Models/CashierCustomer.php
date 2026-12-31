<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A customer of one shop, remembered from its own sales. */
class CashierCustomer extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['latitude' => 'float', 'longitude' => 'float', 'last_sale_at' => 'datetime'];
    }
}
