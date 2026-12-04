<?php

namespace App\Observers;

use App\Models\OrderItem;
use App\Services\Partners\PartnerOnlineOrderService;
use Illuminate\Support\Facades\Schema;

/** New order line: reserve a partner family product (may refuse the order, before any payment). */
class PartnerOnlineItemObserver
{
    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('partner_online_reservations');
    }

    public function created(OrderItem $item): void
    {
        if (self::ready()) {
            app(PartnerOnlineOrderService::class)->reserve($item);
        }
    }
}
