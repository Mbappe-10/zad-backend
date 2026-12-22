<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Every price a raw material had, so a cost jump can be traced to its day. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cashier_material_prices')) {
            Schema::create('cashier_material_prices', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('material_id')->index();
                $table->unsignedBigInteger('store_id');
                $table->decimal('unit_cost', 12, 3);
                $table->decimal('previous_cost', 12, 3)->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        // Price history is kept.
    }
};
