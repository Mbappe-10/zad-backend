<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The customer's consent to keep the phone number (loyalty card, order and offer messages). */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['cashier_loyalty_members', 'cashier_self_orders'] as $table) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'phone_consent_at')) {
                Schema::table($table, function (Blueprint $t): void {
                    $t->timestamp('phone_consent_at')->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['cashier_loyalty_members', 'cashier_self_orders'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'phone_consent_at')) {
                Schema::table($table, function (Blueprint $t): void {
                    $t->dropColumn('phone_consent_at');
                });
            }
        }
    }
};
