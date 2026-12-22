<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per cashier checkout attempt (X-Sale-Key), so a resent sale is answered
 * with the first result instead of issuing a second invoice. A short-lived cache,
 * not a financial record.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cashier_sale_requests')) {
            return;
        }
        Schema::create('cashier_sale_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('scope', 64);
            $table->string('sale_key', 64);
            $table->unsignedSmallInteger('status')->nullable();
            $table->longText('response')->nullable();
            $table->timestamp('created_at')->nullable()->index();
            $table->unique(['scope', 'sale_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cashier_sale_requests');
    }
};
