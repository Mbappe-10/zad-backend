<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «زاد AI» batches 2–3: owner settings (fixed costs, goal, lock, alert switches), alerts sent, who opened it. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('zad_ai_settings')) {
            Schema::create('zad_ai_settings', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('store_id')->unique();
                $t->json('settings')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('zad_ai_alerts')) {
            Schema::create('zad_ai_alerts', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('store_id');
                $t->string('kind', 20);
                $t->string('dedupe_key', 120)->unique();
                $t->string('title', 180);
                $t->string('body', 600);
                $t->timestamps();
                $t->index(['store_id', 'created_at']);
            });
        }
        if (! Schema::hasTable('zad_ai_access_log')) {
            Schema::create('zad_ai_access_log', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('store_id');
                $t->string('staff_key', 20);
                $t->string('name', 80)->nullable();
                $t->timestamps();
                $t->index(['store_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('zad_ai_access_log');
        Schema::dropIfExists('zad_ai_alerts');
        Schema::dropIfExists('zad_ai_settings');
    }
};
