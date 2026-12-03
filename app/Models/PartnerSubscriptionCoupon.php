<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Discount on the partner plan only. Managed by ZAD Sync admins; never usable on orders or other plans. */
class PartnerSubscriptionCoupon extends Model
{
    protected $fillable = [
        'code', 'name', 'description', 'discount_type', 'discount_value', 'starts_at', 'ends_at',
        'max_redemptions', 'per_partner_limit', 'audience', 'partner_ids', 'applies_to', 'duration_days',
        'combinable_with_offer', 'recurring', 'status', 'redeemed_count', 'discount_total_halalas',
        'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'discount_value' => 'decimal:2',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'max_redemptions' => 'integer',
            'per_partner_limit' => 'integer',
            'partner_ids' => 'array',
            'duration_days' => 'array',
            'combinable_with_offer' => 'boolean',
            'recurring' => 'boolean',
            'redeemed_count' => 'integer',
            'discount_total_halalas' => 'integer',
        ];
    }
}
