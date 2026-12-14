<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «الملف الضريبي والمحاسبي» of a cashier shop: the package its owner hands to the accountant and uses for the
 * VAT return. Built in the background from the original records; the file is kept for a while, the records forever.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cashier_archive_jobs')) {
            return;
        }
        Schema::create('cashier_archive_jobs', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('store_id')->index();
            $t->string('scope', 10);
            $t->date('from');
            $t->date('to');
            $t->boolean('auto')->default(false);
            $t->string('status', 12)->default('queued')->index(); // queued, running, ready, failed, expired
            $t->unsignedTinyInteger('progress')->default(0);
            $t->string('stage', 160)->nullable();
            $t->string('requested_by_name', 120)->nullable();
            $t->string('disk', 20)->nullable();
            $t->string('path')->nullable();
            $t->string('file_name')->nullable();
            $t->unsignedInteger('files')->default(0);
            $t->unsignedBigInteger('bytes')->default(0);
            $t->string('sha256', 64)->nullable();
            $t->json('summary')->nullable();
            $t->text('error')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->unsignedInteger('download_count')->default(0);
            $t->timestamp('first_downloaded_at')->nullable();
            $t->timestamp('last_downloaded_at')->nullable();
            $t->string('last_downloaded_by', 120)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cashier_archive_jobs');
    }
};
