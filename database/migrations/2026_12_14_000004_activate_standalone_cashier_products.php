<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Standalone cashier products never wait for platform approval: approve the ones that were left pending. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('products') || ! Schema::hasTable('stores')) {
            return;
        }
        DB::table('products')->where('status', 'pending')
            ->whereIn('store_id', DB::table('stores')->where('status', 'cashier_only')->select('id'))
            ->update(['status' => 'active', 'updated_at' => now()]);
    }

    public function down(): void {}
};
