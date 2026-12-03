<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Append-only: nothing in the app updates or deletes these rows. */
class PartnerCouponAudit extends Model
{
    protected $fillable = ['coupon_type', 'coupon_id', 'partner_account_id', 'actor_id', 'actor_role', 'action', 'before', 'after', 'reason', 'ip_address'];

    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array'];
    }
}
