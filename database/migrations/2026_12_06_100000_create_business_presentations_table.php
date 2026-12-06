<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('business_presentations')) {
            return;
        }

        Schema::create('business_presentations', function (Blueprint $table) {
            $table->id();
            $table->string('token_hash', 64)->unique();
            $table->text('token_encrypted');
            $table->string('purpose', 32);
            $table->string('deck', 32);
            $table->string('recipient_name', 160);
            $table->string('organization', 160)->nullable();
            $table->text('internal_note')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedInteger('views_count')->default(0);
            $table->timestamp('last_viewed_at')->nullable();
            $table->timestamps();
            $table->index(['purpose', 'expires_at']);
        });
    }

    public function down(): void
    {
        // Non-destructive by project rule: business presentation records are kept.
    }
};
