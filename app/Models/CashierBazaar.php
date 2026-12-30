<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CashierBazaar extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['opened_at' => 'datetime', 'closed_at' => 'datetime'];
    }
}
