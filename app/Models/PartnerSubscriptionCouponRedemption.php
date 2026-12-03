<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerSubscriptionCouponRedemption extends Model
{
    protected $fillable = ['coupon_id', 'purchase_id', 'partner_account_id', 'discount_halalas', 'status'];

    protected function casts(): array
    {
        return ['discount_halalas' => 'integer'];
    }
}
