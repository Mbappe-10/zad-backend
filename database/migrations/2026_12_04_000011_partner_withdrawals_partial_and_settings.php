<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Partial withdrawals (the request itself is the reserve against the family's dues; a later statement nets it),
 * the partner's own payout settings, and the temporary IBAN certificate (encrypted in the database, erased after the decision).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_settlement_requests', function (Blueprint $t): void {
            $t->decimal('available_before', 12, 2)->nullable();
            $t->json('snapshot')->nullable();
            $t->string('payout_reference', 120)->nullable();
            $t->longText('payout_proof')->nullable();
            $t->char('payout_proof_sha256', 64)->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->string('paid_by_name', 120)->nullable();
            $t->longText('iban_certificate')->nullable();          // encrypted data URL, temporary
            $t->string('iban_certificate_mime', 40)->nullable();
            $t->char('iban_certificate_sha256', 64)->nullable();
            $t->boolean('iban_certificate_match')->nullable();
            $t->string('iban_certificate_reviewed_by', 120)->nullable();
            $t->timestamp('iban_certificate_reviewed_at')->nullable();
            $t->timestamp('iban_certificate_deleted_at')->nullable();
            $t->unsignedSmallInteger('iban_certificate_delete_attempts')->default(0);
            $t->boolean('retention_hold')->default(false);          // a dispute or legal need keeps the certificate
            $t->foreignId('absorbed_settlement_id')->nullable()->constrained('partner_settlements')->restrictOnDelete();
        });
        Schema::table('partner_accounts', function (Blueprint $t): void {
            $t->unsignedSmallInteger('withdrawal_wait_days')->default(5);
            $t->boolean('withdrawal_cash_enabled')->default(true);
            $t->boolean('withdrawal_bank_enabled')->default(true);
            $t->boolean('withdrawal_notifications')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('partner_accounts', fn (Blueprint $t) => $t->dropColumn(['withdrawal_wait_days', 'withdrawal_cash_enabled', 'withdrawal_bank_enabled', 'withdrawal_notifications']));
        Schema::table('partner_settlement_requests', function (Blueprint $t): void {
            $t->dropConstrainedForeignId('absorbed_settlement_id');
            $t->dropColumn(['available_before', 'snapshot', 'payout_reference', 'payout_proof', 'payout_proof_sha256', 'paid_at', 'paid_by_name',
                'iban_certificate', 'iban_certificate_mime', 'iban_certificate_sha256', 'iban_certificate_match', 'iban_certificate_reviewed_by',
                'iban_certificate_reviewed_at', 'iban_certificate_deleted_at', 'iban_certificate_delete_attempts', 'retention_hold']);
        });
    }
};
