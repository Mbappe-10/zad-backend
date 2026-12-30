<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** «على كيفك»: a customer's request for something not on the menu. */
class CustomRequest extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'delivery_at' => 'datetime',
            'expires_at' => 'datetime',
            'budget_min' => 'decimal:2',
            'budget_max' => 'decimal:2',
            'latitude' => 'float',
            'longitude' => 'float',
            'address' => 'array',
            'bulk_items' => 'array',
            'price_adjustments' => 'array',
            'external_driver' => 'array',
        ];
    }

    /** A wholesale request: chosen products and quantities, to one store. */
    public function isBulk(): bool
    {
        return ! empty($this->bulk_items);
    }

    /** What notices call it. */
    public function label(): string
    {
        return $this->isBulk() ? 'الجملة' : '«على كيفك»';
    }

    public function participants(): HasMany
    {
        return $this->hasMany(CustomRequestStore::class);
    }

    public function offers(): HasMany
    {
        return $this->hasMany(CustomOffer::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(CustomMessage::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function targetStore(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'target_store_id');
    }
}
