<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A family invited into a «على كيفك» request (one chat thread per family). */
class CustomRequestStore extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['distance_km' => 'float', 'customer_read_at' => 'datetime', 'family_read_at' => 'datetime'];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(CustomRequest::class, 'custom_request_id');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
