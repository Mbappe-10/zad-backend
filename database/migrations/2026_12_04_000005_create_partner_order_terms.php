<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P1.5: the commercial terms of a partner-store order, frozen when the order is placed:
 * which partner, its ZAD Sync rate at that moment, and the base it applies to.
 * The settlement reads this row and never the partner's current rate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_order_terms', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('order_id')->unique()->constrained('orders')->restrictOnDelete();
            $t->foreignId('partner_account_id')->constrained('partner_accounts')->restrictOnDelete();
            $t->foreignId('store_id')->constrained('stores')->restrictOnDelete();
            $t->decimal('zad_rate', 5, 2);
            $t->string('rate_source', 20);   // partner (admin override) | plan (partner plan default)
            $t->string('basis', 60);         // products_subtotal_before_partner_discount
            $t->string('channel', 20);       // zad_market
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_order_terms');
    }
};
