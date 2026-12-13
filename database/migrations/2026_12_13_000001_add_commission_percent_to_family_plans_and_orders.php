<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Per-plan commission on family orders; orders freeze the value they were placed with. */
    private const DEFAULTS = ['gold' => 10, 'silver' => 15, 'free' => 22];

    public function up(): void
    {
        if (Schema::hasTable('family_store_plans') && ! Schema::hasColumn('family_store_plans', 'commission_percent')) {
            Schema::table('family_store_plans', function (Blueprint $table) {
                $table->decimal('commission_percent', 5, 2)->nullable()->after('sort_order');
            });
            foreach (self::DEFAULTS as $code => $pct) {
                DB::table('family_store_plans')->where('code', $code)->whereNull('commission_percent')
                    ->update(['commission_percent' => $pct]);
            }
        }

        if (Schema::hasTable('orders') && ! Schema::hasColumn('orders', 'family_commission_percent')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->decimal('family_commission_percent', 5, 2)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'family_commission_percent')) {
            Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('family_commission_percent'));
        }
        if (Schema::hasColumn('family_store_plans', 'commission_percent')) {
            Schema::table('family_store_plans', fn (Blueprint $table) => $table->dropColumn('commission_percent'));
        }
    }
};
