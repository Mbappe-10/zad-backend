<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «تقييمات قوقل»: the shop's Google review link, and the stars its customers gave after collecting. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('stores', 'google_review_url')) {
            Schema::table('stores', function (Blueprint $table): void {
                $table->string('google_review_url', 500)->nullable();
            });
        }
        if (! Schema::hasTable('cashier_order_reviews')) {
            Schema::create('cashier_order_reviews', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
                // The public token of the receipt or of the self-order: one rating for each order.
                $table->string('order_token', 64)->unique();
                $table->unsignedInteger('order_no')->nullable();
                $table->unsignedTinyInteger('stars')->nullable();
                $table->timestamp('google_opened_at')->nullable();
                $table->timestamps();
                $table->index(['store_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cashier_order_reviews');
        if (Schema::hasColumn('stores', 'google_review_url')) {
            Schema::table('stores', function (Blueprint $table): void {
                $table->dropColumn('google_review_url');
            });
        }
    }
};
