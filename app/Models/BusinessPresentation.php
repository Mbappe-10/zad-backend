<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BusinessPresentation extends Model
{
    protected $fillable = [
        'token_hash', 'token_encrypted', 'purpose', 'deck', 'recipient_name', 'organization',
        'recipient_phone', 'device_limit', 'acknowledged_at', 'ack_ip', 'blocked_count', 'last_blocked_at',
        'internal_note', 'expires_at', 'revoked_at', 'created_by', 'views_count', 'last_viewed_at',
    ];

    protected $hidden = ['token_hash', 'token_encrypted'];

    protected function casts(): array
    {
        return [
            'token_encrypted' => 'encrypted',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_viewed_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'last_blocked_at' => 'datetime',
            'device_limit' => 'integer',
        ];
    }

    public function status(): string
    {
        if ($this->revoked_at) {
            return 'revoked';
        }

        return $this->expires_at->isPast() ? 'expired' : 'active';
    }
}
