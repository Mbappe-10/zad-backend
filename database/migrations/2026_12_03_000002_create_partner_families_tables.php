<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Partner phase 1: the partner's own productive families (separate from market families),
 * its invite link, branches, brand («هويتي») and the family portal sessions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_accounts', function (Blueprint $table): void {
            $table->string('brand_name', 80)->nullable();
            $table->string('brand_tagline', 160)->nullable();
            $table->string('brand_color', 7)->nullable();
            // Small logo kept as a data URL so it survives redeploys without a file disk.
            $table->text('brand_logo')->nullable();
        });

        Schema::create('partner_branches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_account_id')->constrained('partner_accounts')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('city', 60)->nullable();
            $table->string('address', 200)->nullable();
            $table->string('phone', 20)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['partner_account_id', 'name']);
        });

        Schema::create('partner_invites', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_account_id')->constrained('partner_accounts')->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->text('token'); // encrypted, so the partner can copy the same link again
            $table->string('status', 20)->default('active'); // active | revoked
            $table->unsignedInteger('joins_count')->default(0);
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['partner_account_id', 'status']);
        });

        Schema::create('partner_families', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_account_id')->constrained('partner_accounts')->cascadeOnDelete();
            $table->foreignId('partner_branch_id')->nullable()->constrained('partner_branches')->nullOnDelete();
            $table->foreignId('partner_invite_id')->nullable()->constrained('partner_invites')->nullOnDelete();
            $table->string('owner_name', 80);
            $table->string('store_name', 80);
            $table->string('phone', 20);
            $table->text('national_id'); // encrypted
            $table->string('national_id_last4', 4);
            $table->string('fl_number', 30)->nullable(); // وثيقة العمل الحر
            $table->string('city', 60)->nullable();
            $table->string('status', 20)->default('pending'); // pending | active | suspended | rejected
            $table->string('status_reason', 300)->nullable();
            $table->string('pin_hash');
            $table->timestamp('consent_at');
            $table->string('consent_ip', 45)->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
            $table->unique(['partner_account_id', 'phone']);
            $table->index(['partner_account_id', 'status']);
        });

        Schema::create('partner_family_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_family_id')->constrained('partner_families')->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('partner_family_audits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_account_id')->constrained('partner_accounts')->cascadeOnDelete();
            $table->foreignId('partner_family_id')->nullable()->constrained('partner_families')->nullOnDelete();
            $table->string('actor', 20); // partner | family | system
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('action', 40);
            $table->json('changes')->nullable();
            $table->string('reason', 300)->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['partner_account_id', 'partner_family_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_family_audits');
        Schema::dropIfExists('partner_family_sessions');
        Schema::dropIfExists('partner_families');
        Schema::dropIfExists('partner_invites');
        Schema::dropIfExists('partner_branches');
        Schema::table('partner_accounts', function (Blueprint $table): void {
            $table->dropColumn(['brand_name', 'brand_tagline', 'brand_color', 'brand_logo']);
        });
    }
};
