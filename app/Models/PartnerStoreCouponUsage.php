<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerStoreCouponUsage extends Model
{
    protected $fillable = ['coupon_id', 'order_ref', 'customer_key', 'subtotal_halalas', 'discount_halalas', 'status'];

    protected function casts(): array
    {
        return ['subtotal_halalas' => 'integer', 'discount_halalas' => 'integer'];
    }
}
