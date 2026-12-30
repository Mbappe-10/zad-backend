<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One line of the credit book. Written once; corrected only by an opposite line. */
class CashierCreditEntry extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'due_on' => 'date:Y-m-d'];
    }
}
