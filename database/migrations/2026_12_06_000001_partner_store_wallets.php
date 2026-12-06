<?php

use App\Models\ProductiveFamily;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Existing partners get their store wallet now (balance zero). Only inserts missing wallets; nothing is changed or deleted.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('partner_accounts') || ! Schema::hasTable('wallets')) {
            return;
        }
        $families = DB::table('partner_accounts')->whereNotNull('productive_family_id')->pluck('productive_family_id');
        foreach ($families as $id) {
            $exists = DB::table('wallets')->where('owner_type', ProductiveFamily::class)->where('owner_id', $id)->where('currency', 'SAR')->exists();
            if (! $exists) {
                DB::table('wallets')->insert(['owner_type' => ProductiveFamily::class, 'owner_id' => $id, 'currency' => 'SAR',
                    'available_balance' => 0, 'pending_balance' => 0, 'is_frozen' => false, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        // Wallets are financial records: never removed.
    }
};
