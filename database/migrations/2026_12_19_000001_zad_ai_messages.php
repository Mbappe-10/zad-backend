<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «زاد AI» chat: kept 24 hours, then deleted hourly. Holds questions and answers only. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('zad_ai_messages')) {
            return;
        }
        Schema::create('zad_ai_messages', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('store_id');
            $t->string('staff_key', 20)->default('owner');
            $t->string('role', 10); // user | assistant
            $t->string('body', 500)->nullable();
            $t->json('answer')->nullable();
            $t->timestamps();
            $t->index(['store_id', 'staff_key', 'id']);
            $t->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zad_ai_messages');
    }
};
