<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «شاشتك في جوالك»: a fixed QR sticker on each counter. The customer scans it, his phone shows
 * his order while the cashier rings it up, and after paying the same page is his receipt,
 * pager and loyalty card. A station is one counter; a session is one customer at it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cashier_mirror_stations')) {
            Schema::create('cashier_mirror_stations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('store_id')->constrained()->cascadeOnDelete();
                $table->string('name', 40);
                $table->string('token', 40)->unique();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('cashier_mirror_sessions')) {
            Schema::create('cashier_mirror_sessions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('store_id')->constrained()->cascadeOnDelete();
                $table->foreignId('station_id')->constrained('cashier_mirror_stations')->cascadeOnDelete();
                // sha256 of a random key kept only in the customer's browser.
                $table->string('client_hash', 64)->nullable()->index();
                $table->string('status', 10)->default('open'); // open, paid
                $table->json('cart')->nullable();
                $table->json('result')->nullable();
                $table->unsignedBigInteger('sale_receipt_id')->nullable();
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamps();
                $table->index(['station_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cashier_mirror_sessions');
        Schema::dropIfExists('cashier_mirror_stations');
    }
};
