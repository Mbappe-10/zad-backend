<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When the subscription invoice reached the buyer's email, so the server sends it once and never misses one. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('family_store_purchases', 'receipt_emailed_at')) {
            Schema::table('family_store_purchases', function (Blueprint $table): void {
                $table->timestamp('receipt_emailed_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('family_store_purchases', 'receipt_emailed_at')) {
            Schema::table('family_store_purchases', fn (Blueprint $table) => $table->dropColumn('receipt_emailed_at'));
        }
    }
};
