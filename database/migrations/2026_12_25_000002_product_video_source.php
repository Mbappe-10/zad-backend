<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «platform»: the clip was added from the dashboard, so the market shows it whatever the family's plan. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'video_source')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->string('video_source', 16)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'video_source')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->dropColumn('video_source');
            });
        }
    }
};
