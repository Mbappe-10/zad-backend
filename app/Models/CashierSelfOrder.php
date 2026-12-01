<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CashierSelfOrder extends Model
{
    public const WAITING = 'waiting';
    public const TAKEN = 'taken';
    public const PAID = 'paid';
    public const CANCELLED = 'cancelled';

    protected $table = 'cashier_self_orders';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'items' => 'array',
            'total' => 'decimal:2',
            'taken_at' => 'datetime',
            'paid_at' => 'datetime',
            'eta_set_at' => 'datetime',
            'ready_at' => 'datetime',
            'collected_at' => 'datetime',
        ];
    }
}
