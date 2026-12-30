<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CashierCreditCustomer extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['credit_limit' => 'decimal:2', 'stopped' => 'boolean'];
    }

    public function entries(): HasMany
    {
        return $this->hasMany(CashierCreditEntry::class, 'customer_id');
    }
}
