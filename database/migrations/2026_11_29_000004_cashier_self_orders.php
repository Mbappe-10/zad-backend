<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Self-service ordering at the counter: the customer scans the store's QR, picks
 * from the menu and sends the order; the cashier takes payment and rings it up.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cashier_self_orders')) {
            Schema::create('cashier_self_orders', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
                $table->unsignedInteger('number');
                $table->string('public_token', 48)->unique();
                $table->json('items');
                $table->decimal('total', 12, 2)->default(0);
                $table->string('customer_name', 60)->nullable();
                $table->string('customer_phone', 20)->nullable();
                $table->string('note', 200)->nullable();
                $table->string('status', 20)->default('waiting')->index();
                $table->foreignId('sale_receipt_id')->nullable()->constrained('sale_receipts')->nullOnDelete();
                $table->string('client_ip', 64)->nullable();
                $table->timestamp('taken_at')->nullable();
                $table->timestamp('paid_at')->nullable();
                $table->timestamps();
                $table->index(['store_id', 'status', 'created_at']);
            });
        }

        if (Schema::hasTable('stores')) {
            Schema::table('stores', function (Blueprint $table): void {
                if (! Schema::hasColumn('stores', 'self_order_token')) {
                    $table->string('self_order_token', 40)->nullable()->unique();
                }
                if (! Schema::hasColumn('stores', 'self_order_enabled')) {
                    $table->boolean('self_order_enabled')->default(true);
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cashier_self_orders');
    }
};
