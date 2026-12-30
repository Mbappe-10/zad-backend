<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CashierBulkOrder extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['items' => 'array', 'vat' => 'boolean', 'total' => 'decimal:2', 'deliver_at' => 'datetime'];
    }

    public function payments(): HasMany
    {
        return $this->hasMany(CashierBulkPayment::class, 'bulk_order_id');
    }
}
