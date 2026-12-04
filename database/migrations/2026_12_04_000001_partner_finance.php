<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Partner finance: its commission on each family product (a default, overridable per product),
 * frozen on every sold line, and settlements that pay families what is due.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_accounts', function (Blueprint $table): void {
            $table->decimal('families_commission_rate', 5, 2)->default(20);
        });
        Schema::table('partner_family_products', function (Blueprint $table): void {
            $table->decimal('commission_rate', 5, 2)->nullable(); // null = the partner's default
        });
        Schema::create('partner_settlements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_account_id')->constrained('partner_accounts')->cascadeOnDelete();
            $table->string('number', 30)->unique();
            $table->date('period_from')->nullable();
            $table->date('period_to')->nullable();
            $table->json('families'); // per family: id, name, sales, commission, due, items
            $table->decimal('sales_total', 12, 2);
            $table->decimal('commission_total', 12, 2);
            $table->decimal('family_total', 12, 2);
            $table->unsignedInteger('items_count');
            $table->string('note', 300)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
        Schema::table('partner_sale_items', function (Blueprint $table): void {
            $table->decimal('commission_rate', 5, 2)->default(0);
            $table->decimal('commission_amount', 12, 2)->default(0);
            $table->decimal('family_amount', 12, 2)->default(0);
            $table->foreignId('partner_settlement_id')->nullable()->constrained('partner_settlements')->nullOnDelete();
        });
        // Lines sold before commissions existed: the default 20%.
        DB::table('partner_sale_items')->update([
            'commission_rate' => 20,
            'commission_amount' => DB::raw('ROUND(line_total * 0.2, 2)'),
            'family_amount' => DB::raw('line_total - ROUND(line_total * 0.2, 2)'),
        ]);
    }

    public function down(): void
    {
        Schema::table('partner_sale_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('partner_settlement_id');
            $table->dropColumn(['commission_rate', 'commission_amount', 'family_amount']);
        });
        Schema::dropIfExists('partner_settlements');
        Schema::table('partner_family_products', fn (Blueprint $t) => $t->dropColumn('commission_rate'));
        Schema::table('partner_accounts', fn (Blueprint $t) => $t->dropColumn('families_commission_rate'));
    }
};
