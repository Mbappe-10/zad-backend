<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomMessage extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }
}
