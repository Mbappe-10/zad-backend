<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerSale extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['seller' => 'array', 'agent' => 'array', 'subtotal' => 'decimal:2', 'vat' => 'decimal:2', 'total' => 'decimal:2'];
    }

    public function items(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(PartnerSaleItem::class);
    }
}
