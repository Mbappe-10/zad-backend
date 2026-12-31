<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An optional note on a counter sale, and how the shop's owner is called: «المالك» or «المالكة». */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sale_receipts') && ! Schema::hasColumn('sale_receipts', 'note')) {
            Schema::table('sale_receipts', function (Blueprint $table): void {
                $table->string('note', 300)->nullable();
                $table->boolean('note_public')->default(false);
            });
        }
        if (Schema::hasTable('stores') && ! Schema::hasColumn('stores', 'owner_title')) {
            Schema::table('stores', fn (Blueprint $table) => $table->string('owner_title', 10)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('sale_receipts', 'note')) {
            Schema::table('sale_receipts', fn (Blueprint $table) => $table->dropColumn(['note', 'note_public']));
        }
        if (Schema::hasColumn('stores', 'owner_title')) {
            Schema::table('stores', fn (Blueprint $table) => $table->dropColumn('owner_title'));
        }
    }
};
