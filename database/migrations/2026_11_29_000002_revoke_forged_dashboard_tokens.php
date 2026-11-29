<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dashboard tokens are always minted with an expiry and the dashboard:access ability.
 * Any token carrying the dashboard name without them came from an app sign-in that
 * chose the name itself, so it is revoked.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('personal_access_tokens')) {
            return;
        }

        DB::table('personal_access_tokens')
            ->where('name', 'zad-admin-dashboard')
            ->where(function ($query): void {
                $query->whereNull('expires_at')
                    ->orWhere('abilities', 'not like', '%dashboard:access%');
            })
            ->delete();
    }

    public function down(): void
    {
    }
};
