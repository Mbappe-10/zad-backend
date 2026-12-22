<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «الهدر»: what should have come out of a batch, what did, and who recorded it. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cashier_productions') && ! Schema::hasColumn('cashier_productions', 'waste_quantity')) {
            Schema::table('cashier_productions', function (Blueprint $table): void {
                $table->integer('planned_quantity')->nullable();
                $table->integer('waste_quantity')->default(0);
                $table->decimal('waste_cost', 14, 2)->default(0);
                $table->boolean('over_tolerance')->default(false);
                $table->unsignedBigInteger('staff_id')->nullable()->index();
                $table->string('staff_name', 120)->nullable();
            });
        }
        if (! Schema::hasTable('cashier_waste_settings')) {
            Schema::create('cashier_waste_settings', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('store_id')->unique();
                $table->decimal('tolerance_percent', 5, 2)->default(3);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        // Production records are kept.
    }
};
