<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CartReminder extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['subtotal' => 'float', 'offer_min' => 'float', 'offer_cap' => 'float', 'offer_until' => 'datetime', 'sent_at' => 'datetime'];
    }
}
