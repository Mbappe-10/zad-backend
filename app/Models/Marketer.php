<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Marketer extends Model
{
    protected $fillable = ['user_id', 'name', 'nickname', 'phone', 'status', 'coupon_code', 'coupon_record_id', 'coupon_on', 'terms',
        'message_frequency', 'unanswered', 'last_seen_at', 'last_message_at', 'note'];

    protected function casts(): array
    {
        return ['coupon_on' => 'boolean', 'terms' => 'array', 'last_seen_at' => 'datetime', 'last_message_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(MarketerOrder::class);
    }

    public function agreed(): array
    {
        return [...MarketerSetting::current()->terms(), ...array_map('floatval', $this->terms ?? [])];
    }
}
