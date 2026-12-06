<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BusinessPresentation extends Model
{
    protected $fillable = [
        'token_hash', 'token_encrypted', 'purpose', 'deck', 'recipient_name', 'organization',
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
