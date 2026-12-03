<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerSupplyRequest extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['received_at' => 'datetime'];
    }

    public function items(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(PartnerSupplyItem::class);
    }
}
