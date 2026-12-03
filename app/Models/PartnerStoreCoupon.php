<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A coupon a partner creates for its own store. Works only after ZAD Sync approval. */
class PartnerStoreCoupon extends Model
{
    protected $fillable = [
        'partner_account_id', 'store_id', 'code', 'name', 'discount_type', 'discount_value',
        'product_ids', 'category_ids', 'min_order_halalas', 'starts_at', 'ends_at', 'max_uses',
        'per_customer_limit', 'status', 'review_reason', 'pending_admin_changes', 'used_count',
        'sales_total_halalas', 'discount_total_halalas', 'created_by', 'updated_by', 'reviewed_by',
        'reviewed_at', 'expiry_notified_at',
    ];

    protected function casts(): array
    {
        return [
            'discount_value' => 'decimal:2',
            'product_ids' => 'array',
            'category_ids' => 'array',
            'min_order_halalas' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'max_uses' => 'integer',
            'per_customer_limit' => 'integer',
            'pending_admin_changes' => 'array',
            'used_count' => 'integer',
            'sales_total_halalas' => 'integer',
            'discount_total_halalas' => 'integer',
            'reviewed_at' => 'datetime',
            'expiry_notified_at' => 'datetime',
        ];
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(PartnerAccount::class, 'partner_account_id');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
