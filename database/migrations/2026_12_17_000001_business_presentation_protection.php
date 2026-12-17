<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Stronger private links: shop phone on the watermark, a device limit, the pledge, and a log of every opening. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_presentations', function (Blueprint $table) {
            $table->string('recipient_phone', 20)->nullable()->after('organization');
            $table->unsignedTinyInteger('device_limit')->default(2)->after('recipient_phone'); // 0 = no limit
            $table->timestamp('acknowledged_at')->nullable()->after('last_viewed_at');
            $table->string('ack_ip', 45)->nullable()->after('acknowledged_at');
            $table->unsignedInteger('blocked_count')->default(0)->after('ack_ip');
            $table->timestamp('last_blocked_at')->nullable()->after('blocked_count');
        });

        Schema::create('business_presentation_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_presentation_id')->constrained()->cascadeOnDelete();
            $table->string('device_hash', 64);
            $table->boolean('allowed')->default(true);
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 180)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['business_presentation_id', 'device_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_presentation_views');
        Schema::table('business_presentations', function (Blueprint $table) {
            $table->dropColumn(['recipient_phone', 'device_limit', 'acknowledged_at', 'ack_ip', 'blocked_count', 'last_blocked_at']);
        });
    }
};
