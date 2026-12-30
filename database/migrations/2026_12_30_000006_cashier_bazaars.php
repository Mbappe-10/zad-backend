<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «وضع المعارض»: the sales and costs of one fair, to know what it really brought. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cashier_bazaars')) {
            Schema::create('cashier_bazaars', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('store_id')->constrained()->cascadeOnDelete();
                $table->string('name', 120);
                $table->timestamp('opened_at');
                $table->timestamp('closed_at')->nullable();
                $table->timestamps();
                $table->index(['store_id', 'closed_at']);
            });
        }
        foreach (['sale_receipts', 'cashier_expenses'] as $name) {
            if (Schema::hasTable($name) && ! Schema::hasColumn($name, 'bazaar_id')) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->unsignedBigInteger('bazaar_id')->nullable()->index();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['sale_receipts', 'cashier_expenses'] as $name) {
            if (Schema::hasColumn($name, 'bazaar_id')) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->dropIndex(['bazaar_id']);
                    $table->dropColumn('bazaar_id');
                });
            }
        }
        Schema::dropIfExists('cashier_bazaars');
    }
};
