<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketerOrder extends Model
{
    protected $fillable = ['marketer_id', 'order_id', 'coupon_code', 'discount_by', 'share_percent', 'gateway_fee', 'amount', 'fixed_at', 'voided_at'];

    protected function casts(): array
    {
        return ['share_percent' => 'float', 'gateway_fee' => 'float', 'amount' => 'float', 'fixed_at' => 'datetime', 'voided_at' => 'datetime'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class)->withTrashed();
    }

    public function marketer(): BelongsTo
    {
        return $this->belongsTo(Marketer::class);
    }
}
