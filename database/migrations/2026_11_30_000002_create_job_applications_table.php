<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Applications from the company profile «انضم إلينا» form: jobs, partnerships,
        // influencers and marketing agencies. Files are not stored here: applicants
        // send their PDF on WhatsApp.
        Schema::create('job_applications', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 24)->index();
            $table->string('name', 120);
            $table->string('phone', 20);
            $table->string('email', 160);
            $table->string('area', 60)->nullable()->index();
            $table->string('area_other', 120)->nullable();
            $table->string('city', 80)->nullable();
            // Content creators: usernames only. Marketing agencies: company name.
            $table->string('tiktok', 40)->nullable();
            $table->string('snapchat', 40)->nullable();
            $table->string('instagram', 40)->nullable();
            $table->string('company', 120)->nullable();
            $table->text('message')->nullable();
            $table->string('status', 20)->default('new')->index();
            $table->string('ip_hash', 64)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_applications');
    }
};
