<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «دفتر الآجل»: what customers owe a shop. The debt is between the shop and its customer; Zad Sync only
 * keeps the book. Entries are never edited or deleted: a mistake is corrected by an opposite entry.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cashier_credit_customers')) {
            Schema::create('cashier_credit_customers', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('store_id')->constrained()->cascadeOnDelete();
                $table->string('name', 120);
                $table->string('phone', 20);
                $table->decimal('credit_limit', 12, 2)->nullable();
                $table->string('note', 200)->nullable();
                $table->boolean('stopped')->default(false); // no new credit; paying back still works
                $table->timestamps();
                $table->unique(['store_id', 'phone']);
            });
        }
        if (! Schema::hasTable('cashier_credit_entries')) {
            Schema::create('cashier_credit_entries', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->foreignId('customer_id')->constrained('cashier_credit_customers')->cascadeOnDelete();
                $table->string('kind', 12); // sale | payment | return | opening | adjust
                $table->decimal('amount', 12, 2); // more debt is positive, less debt is negative
                $table->unsignedBigInteger('sale_receipt_id')->nullable()->index();
                $table->unsignedBigInteger('sale_return_id')->nullable()->unique();
                $table->unsignedBigInteger('reverses_id')->nullable()->unique();
                $table->string('method', 20)->nullable();
                $table->date('due_on')->nullable();
                $table->string('note', 200)->nullable();
                $table->unsignedBigInteger('staff_id')->nullable();
                $table->string('staff_name', 120)->nullable();
                $table->unsignedBigInteger('shift_id')->nullable()->index();
                $table->timestamps();
                $table->index(['store_id', 'created_at']);
                $table->index(['customer_id', 'id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cashier_credit_entries');
        Schema::dropIfExists('cashier_credit_customers');
    }
};
