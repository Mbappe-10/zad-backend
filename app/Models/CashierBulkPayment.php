<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CashierBulkPayment extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }
}
