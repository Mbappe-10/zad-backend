<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MarketerSetting extends Model
{
    /** Delivered orders in a month → the reward for reaching that number. */
    public const GOALS = [['orders' => 5, 'amount' => 5], ['orders' => 15, 'amount' => 15], ['orders' => 40, 'amount' => 40]];

    public const MESSAGES = [
        'task' => 'صباح الخير يا {الاسم}، مهمة اليوم جاهزة. دقيقة وحدة وتنشرها.',
        'evening' => 'الناس الحين تفكر في العشا. ذكّرهم بكوبونك {الكوبون}.',
        'near' => 'باقي لك {الباقي} وتاخذ مكافأة {المكافأة}.',
        'back' => 'وحشتنا يا {الاسم}. كوبونك {الكوبون} لسه شغال وينتظرك.',
        'weekend' => 'الويكند وقت العزايم. ذكّر أهلك وأصحابك بكوبونك {الكوبون}.',
        'week' => 'هذا الأسبوع وصل لك {طلبات الأسبوع}، وعمولتك {عمولة الأسبوع}.',
    ];

    protected $fillable = ['enabled', 'registration_open', 'messages_enabled', 'discount_percent', 'discount_cap', 'min_subtotal',
        'share_percent', 'min_payout', 'goals', 'messages'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'registration_open' => 'boolean', 'messages_enabled' => 'boolean', 'discount_percent' => 'float',
            'discount_cap' => 'float', 'min_subtotal' => 'float', 'share_percent' => 'float', 'min_payout' => 'float',
            'goals' => 'array', 'messages' => 'array'];
    }

    public static function current(): self
    {
        return self::query()->orderBy('id')->first()
            ?? self::query()->create(['goals' => self::GOALS, 'messages' => self::MESSAGES])->refresh();
    }

    /** @return array{discount_percent: float, discount_cap: float, min_subtotal: float, share_percent: float} */
    public function terms(): array
    {
        return $this->only(['discount_percent', 'discount_cap', 'min_subtotal', 'share_percent']);
    }
}
