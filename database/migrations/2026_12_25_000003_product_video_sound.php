<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Clips were stored without their sound until now: only the ones that have it get a speaker in the market. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'video_sound')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->boolean('video_sound')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'video_sound')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->dropColumn('video_sound');
            });
        }
    }
};
