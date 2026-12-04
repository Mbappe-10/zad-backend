<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P1: returns (credit notes) on agency invoices, the settlement workflow
 * (statement → family approval → payout approval → payout with proof → receipt), and a finance audit log.
 * Every new link is restrictOnDelete: these are financial records.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A return never edits the invoice: it is its own document (credit note) linked to it.
        Schema::create('partner_returns', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('partner_account_id')->constrained('partner_accounts')->restrictOnDelete();
            $t->foreignId('partner_family_id')->constrained('partner_families')->restrictOnDelete();
            $t->foreignId('partner_sale_id')->constrained('partner_sales')->restrictOnDelete();
            $t->unsignedInteger('sequence');
            $t->string('number', 40)->unique();            // CN-{partner}-{seq}
            $t->string('idempotency_key', 64)->nullable(); // one submit = one credit note
            $t->string('reason', 300);
            $t->string('refund_method', 20);               // how the customer got the money back
            $t->decimal('subtotal', 12, 2);
            $t->decimal('vat', 12, 2)->default(0);
            $t->decimal('total', 12, 2);
            $t->json('seller');                            // copied from the invoice
            $t->json('agent');
            $t->string('contract_number', 60)->nullable();
            $t->text('qr')->nullable();                    // only when the invoice had a VAT number
            $t->unsignedBigInteger('created_by')->nullable();
            $t->string('created_by_name', 120)->nullable();
            $t->string('approved_by_name', 120)->nullable();
            $t->timestamps();
            $t->unique(['partner_account_id', 'sequence']);
            $t->unique(['partner_sale_id', 'idempotency_key']);
        });

        Schema::create('partner_return_items', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('partner_return_id')->constrained('partner_returns')->restrictOnDelete();
            $t->foreignId('partner_sale_item_id')->constrained('partner_sale_items')->restrictOnDelete();
            $t->foreignId('partner_family_product_id')->nullable()->constrained('partner_family_products')->restrictOnDelete();
            $t->string('name', 160);
            $t->unsignedInteger('qty');
            $t->decimal('unit_price', 12, 2);
            $t->decimal('line_total', 12, 2);              // positive amounts; the ledger reads them as negative
            $t->decimal('commission_rate', 5, 2);
            $t->decimal('commission_amount', 12, 2);
            $t->decimal('family_amount', 12, 2);
            $t->string('condition', 20);                   // resellable | damaged | expired
            $t->unsignedInteger('restocked_qty')->default(0);
            $t->foreignId('partner_settlement_id')->nullable()->constrained('partner_settlements')->restrictOnDelete();
        });

        Schema::table('partner_settlements', function (Blueprint $t): void {
            // awaiting_families → families_approved → approved → partially_paid → paid; disputed / cancelled on the side.
            $t->string('status', 24)->default('awaiting_families')->index();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->string('approved_by_name', 120)->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('cancelled_at')->nullable();
            $t->string('cancel_reason', 300)->nullable();
        });

        // One payout per family in a settlement: each family is paid (cash or transfer) on its own.
        Schema::create('partner_settlement_payouts', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('partner_settlement_id')->constrained('partner_settlements')->restrictOnDelete();
            $t->foreignId('partner_family_id')->constrained('partner_families')->restrictOnDelete();
            $t->string('method', 20);                      // cash | bank_transfer
            $t->string('reference', 120)->nullable();
            $t->decimal('amount', 12, 2);
            $t->timestamp('paid_at');
            $t->longText('proof')->nullable();             // data URL until P4 moves documents to storage
            $t->string('proof_sha256', 64)->nullable();
            $t->unsignedBigInteger('executed_by')->nullable();
            $t->string('executed_by_name', 120)->nullable();
            $t->string('note', 300)->nullable();
            $t->timestamps();
            $t->unique(['partner_settlement_id', 'partner_family_id']);
        });
        // Settlements made before this change have no payout evidence (no method, reference or proof).
        // They are marked «legacy_unverified», never «paid»: only the family's signed receipt confirms them.
        DB::table('partner_settlements')->update(['status' => 'legacy_unverified']);

        // The family's approval of a statement and its receipt of the money are two different signatures.
        Schema::table('partner_settlement_acks', function (Blueprint $t): void {
            $t->string('kind', 16)->default('receipt');    // statement | receipt
            $t->string('dispute_reason', 300)->nullable(); // statement refused by the family
        });
        Schema::table('partner_settlement_acks', function (Blueprint $t): void {
            $t->dropUnique(['partner_settlement_id', 'partner_family_id']);
            $t->unique(['partner_settlement_id', 'partner_family_id', 'kind']);
        });

        // Who changed what in the partner's money, with before/after. Written by the system only.
        Schema::create('partner_finance_audits', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('partner_account_id')->constrained('partner_accounts')->restrictOnDelete();
            $t->string('action', 40)->index();
            $t->string('actor_type', 20);                  // partner | staff | family | admin | system
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->string('actor_name', 120)->nullable();
            $t->string('ref_type', 40)->nullable();
            $t->unsignedBigInteger('ref_id')->nullable();
            $t->json('before')->nullable();
            $t->json('after')->nullable();
            $t->string('reason', 300)->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['partner_account_id', 'created_at']);
        });
    }

    public function down(): void
    {
        // Never throw away financial records to undo a deploy: refuse while P1 data exists.
        $inUse = DB::table('partner_returns')->exists()
            || DB::table('partner_settlement_acks')->where('kind', 'statement')->exists()
            || DB::table('partner_settlements')->where('status', '!=', 'legacy_unverified')->exists()
            || DB::table('partner_finance_audits')->exists()
            || DB::table('partner_settlement_payouts')->exists();
        if ($inUse) {
            throw new RuntimeException('Rollback refused: returns, statements, open settlements or audit rows exist. Export them first.');
        }
        Schema::dropIfExists('partner_finance_audits');
        Schema::dropIfExists('partner_settlement_payouts');
        Schema::table('partner_settlement_acks', function (Blueprint $t): void {
            $t->dropUnique(['partner_settlement_id', 'partner_family_id', 'kind']);
        });
        Schema::table('partner_settlement_acks', function (Blueprint $t): void {
            $t->unique(['partner_settlement_id', 'partner_family_id']);
            $t->dropColumn(['kind', 'dispute_reason']);
        });
        Schema::table('partner_settlements', function (Blueprint $t): void {
            $t->dropIndex(['status']);
            $t->dropColumn(['status', 'approved_by', 'approved_by_name', 'approved_at', 'cancelled_at', 'cancel_reason']);
        });
        Schema::dropIfExists('partner_return_items');
        Schema::dropIfExists('partner_returns');
    }
};
