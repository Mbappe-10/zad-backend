<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cashier_self_orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('cashier_self_orders', 'eta_minutes')) {
                $table->unsignedSmallInteger('eta_minutes')->nullable();
            }
            if (! Schema::hasColumn('cashier_self_orders', 'eta_set_at')) {
                $table->timestamp('eta_set_at')->nullable();
            }
            if (! Schema::hasColumn('cashier_self_orders', 'ready_at')) {
                $table->timestamp('ready_at')->nullable();
            }
            if (! Schema::hasColumn('cashier_self_orders', 'collected_at')) {
                $table->timestamp('collected_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('cashier_self_orders', function (Blueprint $table): void {
            foreach (['eta_minutes', 'eta_set_at', 'ready_at', 'collected_at'] as $column) {
                if (Schema::hasColumn('cashier_self_orders', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
