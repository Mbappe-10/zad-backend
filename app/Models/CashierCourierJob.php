<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A Zad Sync courier asked for from the cashier, paid from the shop's wallet. */
class CashierCourierJob extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['cost' => 'decimal:2', 'customer_fee' => 'decimal:2', 'from_deposit' => 'decimal:2', 'ready_at' => 'datetime', 'refunded_at' => 'datetime'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
