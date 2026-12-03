<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Partner stores are ordinary market stores: hidden partner stores go to the admin's review like any new store. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('stores')->where('status', 'partner_setup')->update(['status' => 'pending', 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Nothing to undo: a reviewed store keeps its status.
    }
};
