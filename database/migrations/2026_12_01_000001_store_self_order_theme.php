<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('stores', 'self_order_theme')) {
            Schema::table('stores', function (Blueprint $table): void {
                $table->string('self_order_theme', 16)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('stores', 'self_order_theme')) {
            Schema::table('stores', function (Blueprint $table): void {
                $table->dropColumn('self_order_theme');
            });
        }
    }
};
