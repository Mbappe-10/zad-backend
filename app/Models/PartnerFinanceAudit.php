<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Append-only: no update or delete through the application. */
class PartnerFinanceAudit extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Finance audit rows cannot be changed.'));
        static::deleting(fn () => throw new \LogicException('Finance audit rows cannot be deleted.'));
    }
}
