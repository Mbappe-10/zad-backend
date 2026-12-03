<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerFamilyProduct extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['price' => 'decimal:2', 'is_active' => 'boolean'];
    }
}
