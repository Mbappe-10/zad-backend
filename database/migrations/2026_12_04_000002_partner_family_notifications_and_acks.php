<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Family notifications, settlement requests from families, and the family's signed receipt of each payment. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_family_notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_family_id')->constrained('partner_families')->cascadeOnDelete();
            $table->string('type', 40);
            $table->string('title', 120);
            $table->string('body', 400)->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['partner_family_id', 'read_at']);
        });

        Schema::create('partner_settlement_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_account_id')->constrained('partner_accounts')->cascadeOnDelete();
            $table->foreignId('partner_family_id')->constrained('partner_families')->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('note', 300)->nullable();
            $table->string('status', 20)->default('pending'); // pending | settled
            $table->foreignId('partner_settlement_id')->nullable()->constrained('partner_settlements')->nullOnDelete();
            $table->timestamps();
            $table->index(['partner_account_id', 'status']);
        });

        Schema::create('partner_settlement_acks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_settlement_id')->constrained('partner_settlements')->cascadeOnDelete();
            $table->foreignId('partner_family_id')->constrained('partner_families')->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->text('signature');
            $table->timestamp('signed_at');
            $table->string('ip', 45)->nullable();
            $table->timestamps();
            $table->unique(['partner_settlement_id', 'partner_family_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_settlement_acks');
        Schema::dropIfExists('partner_settlement_requests');
        Schema::dropIfExists('partner_family_notifications');
    }
};
