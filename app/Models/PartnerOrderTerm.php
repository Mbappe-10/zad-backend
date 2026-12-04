<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Frozen terms of an order placed in a partner's store (see the migration). Never updated. */
class PartnerOrderTerm extends Model
{
    public const UPDATED_AT = null;

    public const BASIS = 'products_subtotal_before_partner_discount';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['zad_rate' => 'decimal:2', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Order terms are frozen.'));
    }
}
