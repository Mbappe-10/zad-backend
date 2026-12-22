<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The partner's own expenses and the goods spoiled on its shelf. New tables only. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('partner_expenses')) {
            Schema::create('partner_expenses', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('partner_account_id');
                $table->string('category', 20);
                $table->decimal('amount', 12, 2);
                $table->date('spent_on');
                $table->string('note', 200)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->timestamp('deleted_at')->nullable();
                $table->index(['partner_account_id', 'spent_on']);
            });
        }
        if (! Schema::hasTable('partner_shelf_waste')) {
            Schema::create('partner_shelf_waste', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('partner_account_id');
                $table->unsignedBigInteger('partner_family_id');
                $table->unsignedBigInteger('partner_family_product_id');
                $table->string('name', 120);
                $table->unsignedInteger('quantity');
                $table->decimal('value', 12, 2);
                $table->decimal('family_percent', 5, 2);
                $table->decimal('family_amount', 12, 2);
                $table->decimal('partner_amount', 12, 2);
                $table->string('reason', 200)->nullable();
                $table->unsignedBigInteger('recorded_by')->nullable();
                $table->timestamps();
                $table->index(['partner_account_id', 'created_at']);
            });
        }
        if (Schema::hasTable('partner_families') && ! Schema::hasColumn('partner_families', 'waste_share_percent')) {
            Schema::table('partner_families', function (Blueprint $table): void {
                $table->decimal('waste_share_percent', 5, 2)->nullable(); // null = 10%
            });
        }
    }

    public function down(): void
    {
        // Financial records are kept.
    }
};
