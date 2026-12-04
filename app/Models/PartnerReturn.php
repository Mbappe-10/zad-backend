<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A credit note on an agency invoice. The invoice itself is never edited. */
class PartnerReturn extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['seller' => 'array', 'agent' => 'array', 'subtotal' => 'decimal:2', 'vat' => 'decimal:2', 'total' => 'decimal:2'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(PartnerReturnItem::class);
    }
}
