<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MarketMessageSetting extends Model
{
    public const PAGES = ['home', 'stores', 'reels', 'cart', 'payment'];

    protected $fillable = ['enabled', 'first_seconds', 'page_seconds', 'stay_seconds', 'every_seconds', 'pages', 'gateway_fee'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'first_seconds' => 'integer', 'page_seconds' => 'integer', 'stay_seconds' => 'integer',
            'every_seconds' => 'integer', 'pages' => 'array', 'gateway_fee' => 'float'];
    }

    public static function current(): self
    {
        return self::query()->orderBy('id')->first() ?? self::query()->create(['pages' => self::PAGES])->refresh();
    }
}
