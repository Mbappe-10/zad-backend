<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class MarketOffer extends Model
{
    use SoftDeletes;

    /** delivery and half_delivery help with the fee; cheapest, percent and fixed lower the basket; message costs nothing. */
    public const KINDS = ['delivery', 'half_delivery', 'cheapest', 'percent', 'fixed', 'message'];

    /** Set on an offer that is not in the list: the one a cart reminder promised to one customer. */
    public ?string $ownCode = null;

    protected $fillable = ['kind', 'title', 'subtitle', 'details', 'min_subtotal', 'min_items', 'percent', 'max_cost', 'days',
        'first_order_only', 'max_orders', 'starts_on', 'ends_on', 'is_active', 'sort_order', 'created_by'];

    protected function casts(): array
    {
        return ['min_subtotal' => 'float', 'min_items' => 'integer', 'percent' => 'float', 'max_cost' => 'float', 'days' => 'array',
            'first_order_only' => 'boolean', 'max_orders' => 'integer', 'starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d',
            'is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    /** The code its uses are stored under in order_coupon_usages. */
    public function code(): string
    {
        return $this->ownCode ?? 'OFFER-'.$this->id;
    }
}
