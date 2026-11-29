<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * App sign-ins (family, owner, driver, customer) now last 6 hours. Sessions opened
 * before this change had no end, so they get the same 6 hours from now. Dashboard
 * sign-ins keep their own expiry; linked cashier devices and screens use their own
 * device tokens and are not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('personal_access_tokens')) {
            return;
        }

        DB::table('personal_access_tokens')
            ->whereNull('expires_at')
            ->where('name', '!=', 'zad-admin-dashboard')
            ->update(['expires_at' => now()->addHours(6)]);
    }

    public function down(): void
    {
    }
};
