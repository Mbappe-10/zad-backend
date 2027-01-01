<?php

namespace App\Observers;

use App\Models\Driver;
use App\Models\Wallet;

/** An approved courier has a wallet from day one, at zero, not from his first settled ride. */
class DriverWalletObserver
{
    public const WORKING = ['active', 'approved', 'offline', 'busy'];

    public function saved(Driver $driver): void
    {
        if (! in_array($driver->status, self::WORKING, true) || ! ($driver->wasRecentlyCreated || $driver->wasChanged('status'))) {
            return;
        }
        Wallet::query()->firstOrCreate(
            ['owner_type' => Driver::class, 'owner_id' => $driver->id, 'currency' => 'SAR'],
            ['available_balance' => 0, 'pending_balance' => 0, 'is_frozen' => false],
        );
    }
}
