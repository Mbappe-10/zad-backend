<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «على كيفك»: price changes when the admin replaces the family, and an emergency outside courier. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('custom_requests')) {
            Schema::table('custom_requests', function (Blueprint $t): void {
                if (! Schema::hasColumn('custom_requests', 'price_adjustments')) {
                    $t->json('price_adjustments')->nullable();
                }
                if (! Schema::hasColumn('custom_requests', 'external_driver')) {
                    $t->json('external_driver')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('custom_requests')) {
            Schema::table('custom_requests', function (Blueprint $t): void {
                foreach (['price_adjustments', 'external_driver'] as $c) {
                    if (Schema::hasColumn('custom_requests', $c)) {
                        $t->dropColumn($c);
                    }
                }
            });
        }
    }
};
