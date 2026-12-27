<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_ideas', function (Blueprint $table): void {
            $table->id();
            $table->text('body');
            $table->string('status', 12)->default('new')->index();
            $table->string('priority', 10)->default('medium');
            $table->string('source', 12)->default('owner');
            $table->string('source_name', 120)->nullable();
            $table->string('note', 1000)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_ideas');
    }
};
