<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A shop that sells productive families' products on consignment, under its own brand. */
class PartnerAccount extends Model
{
    protected $fillable = [
        'productive_family_id', 'legal_name', 'unified_number', 'signatory_name', 'status',
        'zad_commission_rate', 'partner_commission_rate', 'subscription_ends_at', 'first_paid_at', 'suspended_reason',
        'brand_name', 'brand_tagline', 'brand_color', 'brand_logo', 'families_commission_rate',
    ];

    protected function casts(): array
    {
        return [
            'zad_commission_rate' => 'decimal:2',
            'partner_commission_rate' => 'decimal:2',
            'subscription_ends_at' => 'datetime',
            'first_paid_at' => 'datetime',
        ];
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(ProductiveFamily::class, 'productive_family_id');
    }
}
