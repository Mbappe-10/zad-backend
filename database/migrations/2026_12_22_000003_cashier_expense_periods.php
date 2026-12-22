<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An expense may cover a period (a gas cylinder until it runs out, a monthly power bill). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cashier_expenses') && ! Schema::hasColumn('cashier_expenses', 'period_from')) {
            Schema::table('cashier_expenses', function (Blueprint $table): void {
                $table->date('period_from')->nullable();
                $table->date('period_to')->nullable();
            });
        }
    }

    public function down(): void
    {
        // Financial records are kept.
    }
};
