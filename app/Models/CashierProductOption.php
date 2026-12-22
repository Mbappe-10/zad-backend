<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A choice of one product at the counter («كبير بنكهة»): its own price and recipe. */
class CashierProductOption extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['price' => 'float', 'active' => 'boolean'];
    }

    public function recipe(): HasMany
    {
        return $this->hasMany(CashierOptionRecipeItem::class, 'option_id');
    }
}
