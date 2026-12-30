<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CashierDailyCook extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['cooked' => 'integer', 'carried' => 'integer', 'was_tracked' => 'boolean', 'released' => 'boolean', 'closed_at' => 'datetime', 'leftover' => 'integer'];
    }
}
