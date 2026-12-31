<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A shop puts money in its wallet and asks for a Zad Sync courier from the cashier. The deposit is kept apart
 * from sales money inside the same balance; the ride is an ordinary order for the courier (kind «courier»).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('wallets', 'deposit_balance')) {
            // The part of available_balance that was paid in, not earned.
            Schema::table('wallets', fn (Blueprint $table) => $table->decimal('deposit_balance', 14, 2)->default(0));
        }
        if (! Schema::hasColumn('orders', 'kind')) {
            Schema::table('orders', fn (Blueprint $table) => $table->string('kind', 20)->nullable()->index());
        }
        if (! Schema::hasTable('wallet_topups')) {
            Schema::create('wallet_topups', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('wallet_id')->constrained()->cascadeOnDelete();
                $table->foreignId('store_id')->constrained()->cascadeOnDelete();
                $table->string('code', 12)->unique(); // written in the transfer note, so the owner finds it
                $table->decimal('amount', 12, 2);
                $table->string('sender_name', 120);
                $table->string('status', 12)->default('pending')->index(); // pending | confirmed | rejected
                $table->string('note', 200)->nullable();
                $table->unsignedBigInteger('wallet_transaction_id')->nullable()->unique();
                $table->unsignedBigInteger('requested_by')->nullable();
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('cashier_courier_jobs')) {
            Schema::create('cashier_courier_jobs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('store_id')->constrained()->cascadeOnDelete();
                $table->foreignId('order_id')->unique()->constrained()->cascadeOnDelete();
                $table->unsignedBigInteger('sale_receipt_id')->nullable()->index();
                $table->unsignedBigInteger('wallet_id');
                $table->string('public_token', 40)->unique();
                $table->string('recipient_name', 120)->nullable();
                $table->decimal('cost', 10, 2); // what the shop paid Zad Sync for the ride
                $table->decimal('customer_fee', 10, 2)->default(0); // what the shop put on the invoice
                $table->decimal('from_deposit', 10, 2)->default(0);
                $table->timestamp('ready_at')->nullable();
                $table->timestamp('refunded_at')->nullable();
                $table->timestamps();
                $table->index(['store_id', 'id']);
            });
        }
    }

    public function down(): void
    {
        // Money records stay; only the empty tables of a fresh install are dropped.
        foreach (['cashier_courier_jobs', 'wallet_topups'] as $table) {
            if (Schema::hasTable($table) && ! \Illuminate\Support\Facades\DB::table($table)->exists()) {
                Schema::drop($table);
            }
        }
    }
};
