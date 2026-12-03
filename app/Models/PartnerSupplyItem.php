<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerSupplyItem extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['expires_on' => 'date'];
    }
}
