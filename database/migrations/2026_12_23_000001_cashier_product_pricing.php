<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cashier product sheet: recipes in grams / ml / pieces, options (plain, flavoured, small, large)
 * each with its own recipe and price, a counter price beside the online one, extra costs per unit,
 * and the discount given on single lines. Only adds; nothing existing is removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        // One bought unit (a 20 kg bag) holds «pack_size» of «use_unit» (20000 جم).
        Schema::table('cashier_materials', function (Blueprint $table): void {
            if (! Schema::hasColumn('cashier_materials', 'pack_size')) {
                $table->decimal('pack_size', 14, 3)->nullable();
            }
            if (! Schema::hasColumn('cashier_materials', 'use_unit')) {
                $table->string('use_unit', 10)->nullable();
            }
        });
        Schema::table('cashier_recipe_items', function (Blueprint $table): void {
            if (! Schema::hasColumn('cashier_recipe_items', 'use_quantity')) {
                $table->decimal('use_quantity', 14, 3)->nullable();
            }
        });
        // 5 g of a 20 kg bag is 0.00025 of a bag: the old precision rounded it away.
        Schema::table('cashier_recipe_items', fn (Blueprint $table) => $table->decimal('per_unit', 18, 10)->change());
        Schema::table('cashier_materials', fn (Blueprint $table) => $table->decimal('quantity', 18, 6)->default(0)->change());
        Schema::table('cashier_stock_moves', function (Blueprint $table): void {
            $table->decimal('change', 18, 6)->change();
            $table->decimal('balance', 18, 6)->change();
        });

        if (! Schema::hasTable('cashier_product_pricing')) {
            Schema::create('cashier_product_pricing', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('store_id')->index();
                $table->unsignedBigInteger('product_id')->unique();
                $table->decimal('shop_price', 12, 2)->nullable(); // null = the store price
                $table->decimal('shop_extra_cost', 12, 2)->default(0);
                $table->decimal('online_extra_cost', 12, 2)->default(0);
                // Made when ordered: every sale takes its ingredients from stock.
                $table->boolean('made_to_order')->default(false);
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('cashier_product_options')) {
            Schema::create('cashier_product_options', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('store_id')->index();
                $table->unsignedBigInteger('product_id')->index();
                $table->string('name', 60);
                $table->decimal('price', 12, 2);
                $table->unsignedSmallInteger('sort')->default(0);
                $table->boolean('active')->default(true);
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('cashier_option_recipe_items')) {
            Schema::create('cashier_option_recipe_items', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('option_id')->index();
                $table->unsignedBigInteger('material_id')->index();
                $table->decimal('per_unit', 18, 10);
                $table->decimal('use_quantity', 14, 3)->nullable();
                $table->timestamps();
                $table->unique(['option_id', 'material_id']);
            });
        }
        // What the cashier took off single lines (their price on the receipt is already net).
        if (! Schema::hasColumn('sale_receipts', 'line_discount')) {
            Schema::table('sale_receipts', fn (Blueprint $table) => $table->decimal('line_discount', 12, 2)->default(0));
        }
    }

    public function down(): void
    {
        // Prices, options and recipes are kept.
    }
};
