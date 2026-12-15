<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('stores', 'pager_tone')) {
            Schema::table('stores', function (Blueprint $table) {
                $table->string('pager_tone', 24)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('stores', 'pager_tone')) {
            Schema::table('stores', function (Blueprint $table) {
                $table->dropColumn('pager_tone');
            });
        }
    }
};
