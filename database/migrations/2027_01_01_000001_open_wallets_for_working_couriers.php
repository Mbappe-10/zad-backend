<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Couriers approved before wallets opened with the approval get an empty one. Existing wallets are untouched. */
    public function up(): void
    {
        $now = now();
        DB::table('drivers')->whereNull('deleted_at')->whereIn('status', ['active', 'approved', 'offline', 'busy'])->orderBy('id')->pluck('id')
            ->each(fn ($id) => DB::table('wallets')->insertOrIgnore([
                'owner_type' => 'App\\Models\\Driver', 'owner_id' => $id, 'currency' => 'SAR',
                'available_balance' => 0, 'pending_balance' => 0, 'is_frozen' => false, 'created_at' => $now, 'updated_at' => $now,
            ]));
    }

    public function down(): void
    {
        // Wallets are financial records; they are never deleted.
    }
};
