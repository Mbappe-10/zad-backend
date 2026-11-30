<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('launch_campaigns', function (Blueprint $table): void {
            $table->string('platform', 24)->nullable()->after('status');
            $table->string('external_campaign_id', 64)->nullable()->after('platform');
            $table->boolean('auto_created')->default(false)->after('external_campaign_id');
            $table->index('platform', 'launch_campaign_platform_idx');
        });

        // Daily numbers reported by the ad platform itself (spend, impressions…).
        Schema::create('launch_campaign_ad_stats', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campaign_id')->constrained('launch_campaigns')->cascadeOnDelete();
            $table->date('stat_date');
            $table->unsignedBigInteger('impressions')->default(0);
            $table->unsignedBigInteger('reach')->default(0);
            $table->unsignedBigInteger('clicks')->default(0);
            $table->decimal('spend', 12, 2)->default(0);
            $table->unsignedBigInteger('video_views')->default(0);
            $table->unsignedBigInteger('video_completions')->default(0);
            $table->decimal('avg_watch_seconds', 8, 2)->default(0);
            $table->string('origin', 24)->default('manual');
            $table->timestamps();

            $table->unique(['campaign_id', 'stat_date'], 'launch_ad_stats_campaign_day_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('launch_campaign_ad_stats');
        Schema::table('launch_campaigns', function (Blueprint $table): void {
            $table->dropIndex('launch_campaign_platform_idx');
            $table->dropColumn(['platform', 'external_campaign_id', 'auto_created']);
        });
    }
};
