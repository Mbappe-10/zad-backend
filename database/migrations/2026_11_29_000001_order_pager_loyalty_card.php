<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pager replacement and the digital loyalty card:
 * - a counter sale can carry an order number the customer follows on his phone until it is ready;
 * - every loyalty member gets a card link (QR), and each store a join link to print at the counter.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('sale_receipts', function (Blueprint $table): void {
            if (! Schema::hasColumn('sale_receipts', 'order_no')) {
                $table->unsignedSmallInteger('order_no')->nullable();
                $table->string('order_status', 12)->nullable(); // preparing | ready | collected
                $table->unsignedSmallInteger('order_eta_minutes')->nullable();
                $table->timestamp('order_ready_at')->nullable();
                $table->timestamp('order_collected_at')->nullable();
                $table->index(['store_id', 'order_status']);
            }
        });
        if (Schema::hasTable('cashier_loyalty_members') && ! Schema::hasColumn('cashier_loyalty_members', 'card_token')) {
            Schema::table('cashier_loyalty_members', function (Blueprint $table): void {
                $table->string('card_token', 32)->nullable()->unique();
            });
        }
        if (Schema::hasTable('cashier_loyalty_programs') && ! Schema::hasColumn('cashier_loyalty_programs', 'join_token')) {
            Schema::table('cashier_loyalty_programs', function (Blueprint $table): void {
                $table->string('join_token', 24)->nullable()->unique();
                $table->string('card_color', 9)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('sale_receipts', function (Blueprint $table): void {
            foreach (['order_no', 'order_status', 'order_eta_minutes', 'order_ready_at', 'order_collected_at'] as $c) {
                if (Schema::hasColumn('sale_receipts', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
    }
};
