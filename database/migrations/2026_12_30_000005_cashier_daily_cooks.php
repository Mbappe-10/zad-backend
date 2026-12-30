<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «طبخة اليوم»: how much of a product was made on a day. The live quantity itself stays products.stock_quantity. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cashier_daily_cooks')) {
            return;
        }
        Schema::create('cashier_daily_cooks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('cooked')->default(0);
            $table->unsignedInteger('carried')->default(0); // left from before and still for sale
            $table->boolean('was_tracked')->default(true); // had a quantity before its first cook
            $table->boolean('released')->default(false); // the product left «طبخة اليوم» after it
            $table->timestamp('closed_at')->nullable();
            $table->unsignedInteger('leftover')->nullable();
            $table->string('staff_name', 120)->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'product_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cashier_daily_cooks');
    }
};
