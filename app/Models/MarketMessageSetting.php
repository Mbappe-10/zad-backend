<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MarketMessageSetting extends Model
{
    public const PAGES = ['home', 'stores', 'reels', 'cart', 'payment'];

    protected $fillable = ['enabled', 'first_seconds', 'page_seconds', 'stay_seconds', 'every_seconds', 'pages', 'gateway_fee',
        'cart_enabled', 'cart_after_minutes', 'cart_every_days', 'cart_from_hour', 'cart_to_hour', 'cart_title', 'cart_body',
        'cart_offer_enabled', 'cart_offer_text', 'cart_min_subtotal', 'cart_delivery_cap', 'cart_offer_days'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'first_seconds' => 'integer', 'page_seconds' => 'integer', 'stay_seconds' => 'integer',
            'every_seconds' => 'integer', 'pages' => 'array', 'gateway_fee' => 'float',
            'cart_enabled' => 'boolean', 'cart_after_minutes' => 'integer', 'cart_every_days' => 'integer', 'cart_from_hour' => 'integer',
            'cart_to_hour' => 'integer', 'cart_offer_enabled' => 'boolean', 'cart_min_subtotal' => 'float', 'cart_delivery_cap' => 'float',
            'cart_offer_days' => 'integer'];
    }

    public static function current(): self
    {
        return self::query()->orderBy('id')->first() ?? self::query()->create(['pages' => self::PAGES])->refresh();
    }
}
