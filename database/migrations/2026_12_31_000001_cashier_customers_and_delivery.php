<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The shop's own customers (name, phone, VAT, place) so the cashier types them once, the delivery of a
 * counter sale, and one phone for several branches in the credit book. Nothing existing is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cashier_customers')) {
            Schema::create('cashier_customers', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('store_id')->constrained()->cascadeOnDelete();
                $table->string('match_key', 64); // the same name and phone is the same customer
                $table->string('name', 120);
                $table->string('phone', 20)->nullable();
                $table->string('vat_number', 15)->nullable();
                $table->string('street', 100)->nullable();
                $table->string('building', 10)->nullable();
                $table->string('district', 80)->nullable();
                $table->string('city', 60)->nullable();
                $table->string('postal', 10)->nullable();
                $table->decimal('latitude', 10, 7)->nullable();
                $table->decimal('longitude', 10, 7)->nullable();
                $table->string('place_note', 200)->nullable();
                $table->timestamp('last_sale_at')->nullable();
                $table->timestamps();
                $table->unique(['store_id', 'match_key']);
                $table->index(['store_id', 'last_sale_at']);
            });
        }
        if (Schema::hasTable('sale_receipts') && ! Schema::hasColumn('sale_receipts', 'delivery')) {
            Schema::table('sale_receipts', fn (Blueprint $table) => $table->json('delivery')->nullable());
        }
        if (Schema::hasTable('cashier_credit_customers') && ! Schema::hasIndex('cashier_credit_customers', 'credit_customer_branch_unique')) {
            // The new rule goes in before the old one goes out.
            Schema::table('cashier_credit_customers', fn (Blueprint $table) => $table->unique(['store_id', 'phone', 'name'], 'credit_customer_branch_unique'));
            if (Schema::hasIndex('cashier_credit_customers', ['store_id', 'phone'], 'unique')) {
                Schema::table('cashier_credit_customers', fn (Blueprint $table) => $table->dropUnique(['store_id', 'phone']));
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cashier_customers');
        if (Schema::hasColumn('sale_receipts', 'delivery')) {
            Schema::table('sale_receipts', fn (Blueprint $table) => $table->dropColumn('delivery'));
        }
        // The credit book keeps its branches: two of them may already share a phone.
    }
};
