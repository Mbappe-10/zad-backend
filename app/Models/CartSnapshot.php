<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CartSnapshot extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['subtotal' => 'float', 'changed_at' => 'datetime'];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
