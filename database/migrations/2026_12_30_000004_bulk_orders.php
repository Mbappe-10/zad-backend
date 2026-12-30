<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «طلبات الكميات»: online, a wholesale request to one store that ends as a normal paid order; at the
 * cashier, an order for later with its deposit and payments. Payments are never edited or deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('custom_requests') && ! Schema::hasColumn('custom_requests', 'bulk_items')) {
            Schema::table('custom_requests', function (Blueprint $table): void {
                $table->json('bulk_items')->nullable(); // set = a wholesale request
            });
        }
        if (! Schema::hasTable('cashier_bulk_orders')) {
            Schema::create('cashier_bulk_orders', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('store_id')->constrained()->cascadeOnDelete();
                $table->string('number', 30)->nullable()->unique();
                $table->string('customer_name', 120);
                $table->string('customer_phone', 20);
                $table->json('items');
                $table->boolean('vat')->default(false);
                $table->decimal('total', 12, 2);
                $table->timestamp('deliver_at');
                $table->string('note', 300)->nullable();
                $table->string('status', 12)->default('open'); // open | delivered | cancelled
                $table->string('cancel_reason', 200)->nullable();
                $table->unsignedBigInteger('sale_receipt_id')->nullable()->unique();
                $table->unsignedBigInteger('staff_id')->nullable();
                $table->string('staff_name', 120)->nullable();
                $table->timestamps();
                $table->index(['store_id', 'status', 'deliver_at']);
            });
        }
        if (! Schema::hasTable('cashier_bulk_payments')) {
            Schema::create('cashier_bulk_payments', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->foreignId('bulk_order_id')->constrained('cashier_bulk_orders')->cascadeOnDelete();
                $table->decimal('amount', 12, 2); // received is positive, given back is negative
                $table->string('method', 20);
                $table->unsignedBigInteger('staff_id')->nullable();
                $table->string('staff_name', 120)->nullable();
                $table->unsignedBigInteger('shift_id')->nullable()->index();
                $table->timestamps();
                $table->index(['store_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cashier_bulk_payments');
        Schema::dropIfExists('cashier_bulk_orders');
        if (Schema::hasColumn('custom_requests', 'bulk_items')) {
            Schema::table('custom_requests', fn (Blueprint $table) => $table->dropColumn('bulk_items'));
        }
    }
};
