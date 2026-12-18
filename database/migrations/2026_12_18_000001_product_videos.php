<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // A gold store can attach a short clip to a product; the home «يتجهز الحين» strip plays it.
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            if (! Schema::hasColumn('products', 'video_path')) {
                $table->string('video_path', 255)->nullable();
            }
            if (! Schema::hasColumn('products', 'video_url')) {
                $table->string('video_url', 600)->nullable();
            }
            if (! Schema::hasColumn('products', 'video_published_at')) {
                $table->timestamp('video_published_at')->nullable()->index();
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            foreach (['video_path', 'video_url', 'video_published_at'] as $column) {
                if (Schema::hasColumn('products', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
