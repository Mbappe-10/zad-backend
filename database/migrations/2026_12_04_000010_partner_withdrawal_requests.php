<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «طلب سحب المستحقات»: the family's settlement request becomes a signed withdrawal request (method, bank details,
 * signature) that reserves its due through the existing settlement workflow. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_settlement_requests', function (Blueprint $t): void {
            $t->string('number', 40)->nullable()->unique();
            $t->string('method', 20)->nullable();            // cash | bank_transfer
            $t->string('account_holder', 120)->nullable();
            $t->string('bank_name', 80)->nullable();
            $t->text('iban')->nullable();                     // encrypted
            $t->string('iban_last4', 4)->nullable();
            $t->longText('signature')->nullable();
            $t->timestamp('signed_at')->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('reject_reason', 300)->nullable();
            $t->string('reviewed_by_name', 120)->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->json('cash_handover')->nullable();
            $t->timestamp('completed_at')->nullable();
        });
        Schema::table('partner_accounts', fn (Blueprint $t) => $t->decimal('min_withdrawal', 10, 2)->default(80));
    }

    public function down(): void
    {
        Schema::table('partner_accounts', fn (Blueprint $t) => $t->dropColumn('min_withdrawal'));
        Schema::table('partner_settlement_requests', function (Blueprint $t): void {
            $t->dropUnique(['number']);
            $t->dropColumn(['number', 'method', 'account_holder', 'bank_name', 'iban', 'iban_last4', 'signature', 'signed_at', 'ip',
                'reject_reason', 'reviewed_by_name', 'reviewed_at', 'cash_handover', 'completed_at']);
        });
    }
};
