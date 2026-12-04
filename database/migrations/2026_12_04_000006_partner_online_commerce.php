<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P1.5: a partner's families' products in its online store.
 * - The family product stays the ONE source of quantity (partner_family_products.stock / reserved).
 *   The market `products` row is only its shop-window: name, price, image, visible or not.
 * - An online order reserves quantity line by line (partner_online_reservations), with the terms frozen at
 *   order time; payment turns the reservation into an agency invoice per family (channel «online»).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_family_products', function (Blueprint $t): void {
            $t->string('online_status', 16)->default('hidden'); // hidden | published (the partner decides)
            $t->unsignedInteger('reserved')->default(0);        // held by unpaid online orders
            $t->timestamp('published_at')->nullable();
        });

        Schema::table('products', function (Blueprint $t): void {
            $t->foreignId('partner_family_product_id')->nullable()->unique()
                ->constrained('partner_family_products')->restrictOnDelete();
        });

        Schema::table('partner_sales', function (Blueprint $t): void {
            $t->string('channel', 12)->default('pos');         // pos | online
            $t->foreignId('order_id')->nullable()->constrained('orders')->restrictOnDelete();
            $t->string('payment_reference', 120)->nullable();
            $t->index(['order_id', 'partner_family_id']);
        });

        Schema::table('partner_sale_items', function (Blueprint $t): void {
            // ZAD Sync's commission on this line, owed by the PARTNER (never by the family): 0 at the cashier.
            $t->decimal('zad_rate', 5, 2)->default(0);
            $t->decimal('zad_commission', 12, 2)->default(0);
        });

        Schema::create('partner_online_reservations', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $t->foreignId('order_item_id')->unique()->constrained('order_items')->restrictOnDelete();
            $t->foreignId('partner_account_id')->constrained('partner_accounts')->restrictOnDelete();
            $t->foreignId('partner_family_id')->constrained('partner_families')->restrictOnDelete();
            $t->foreignId('partner_family_product_id')->constrained('partner_family_products')->restrictOnDelete();
            $t->unsignedInteger('qty');
            // Frozen when the customer placed the order.
            $t->decimal('unit_price', 12, 2);
            $t->decimal('commission_rate', 5, 2);
            $t->decimal('zad_rate', 5, 2);
            $t->string('contract_number', 60);
            $t->string('vat_number', 20)->nullable();
            $t->string('status', 16)->default('reserved');     // reserved | consumed | released | review
            $t->foreignId('partner_sale_id')->nullable()->constrained('partner_sales')->restrictOnDelete();
            $t->string('note', 300)->nullable();
            $t->timestamps();
            $t->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_online_reservations');
        Schema::table('partner_sale_items', fn (Blueprint $t) => $t->dropColumn(['zad_rate', 'zad_commission']));
        Schema::table('partner_sales', function (Blueprint $t): void {
            $t->dropIndex(['order_id', 'partner_family_id']);
            $t->dropConstrainedForeignId('order_id');
            $t->dropColumn(['channel', 'payment_reference']);
        });
        Schema::table('products', fn (Blueprint $t) => $t->dropConstrainedForeignId('partner_family_product_id'));
        Schema::table('partner_family_products', fn (Blueprint $t) => $t->dropColumn(['online_status', 'reserved', 'published_at']));
    }
};
