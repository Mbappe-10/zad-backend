<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agency contracts (عقود الوكالة بالعمولة) between a partner and each of its families.
 * The partner writes and publishes its template; each family signs the published version.
 * Signed copies keep a snapshot of the text and both parties, and are never edited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_agency_templates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_account_id')->constrained('partner_accounts')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('title', 160);
            $table->longText('body');
            $table->json('partner_party')->nullable();
            $table->text('stamp')->nullable(); // data URL
            $table->string('status', 20)->default('draft'); // draft | published | archived
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->unique(['partner_account_id', 'version']);
            $table->index(['partner_account_id', 'status']);
        });

        Schema::create('partner_agency_signatures', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_account_id')->constrained('partner_accounts')->cascadeOnDelete();
            $table->foreignId('partner_family_id')->constrained('partner_families')->cascadeOnDelete();
            $table->foreignId('partner_agency_template_id')->constrained('partner_agency_templates')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('contract_number', 40)->unique();
            $table->string('title', 160);
            $table->longText('body');
            $table->json('partner_party')->nullable();
            $table->json('family_party');
            $table->text('stamp')->nullable();
            $table->text('signature'); // data URL
            $table->timestamp('signed_at');
            $table->string('ip', 45)->nullable();
            $table->string('status', 20)->default('signed'); // signed | revoked
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoke_reason', 300)->nullable();
            $table->timestamps();
            $table->unique(['partner_family_id', 'partner_agency_template_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_agency_signatures');
        Schema::dropIfExists('partner_agency_templates');
    }
};
