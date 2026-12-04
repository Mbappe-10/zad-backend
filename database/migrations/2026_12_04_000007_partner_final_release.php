<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Final partner release (P1.5 decisions, P2, P3, P4):
 *  - ZAD Sync's commission reversed on the returned part of an online sale (frozen per return line);
 *  - closings (shift / day / month) with their snapshot and hash, adjustments, statement imports;
 *  - manual external / expected supplies for the tax calculator;
 *  - a log of archive downloads (the archive itself is built on request, never stored).
 * Additive only: no existing column changes, nothing deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_return_items', function (Blueprint $t): void {
            $t->decimal('zad_commission', 12, 2)->default(0);
        });

        Schema::create('partner_closings', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('partner_account_id')->constrained('partner_accounts')->restrictOnDelete();
            $t->string('kind', 10); // shift | day | month
            $t->dateTime('period_start');
            $t->dateTime('period_end');
            $t->string('cashier_name', 120)->nullable();
            $t->json('totals');
            $t->decimal('counted_cash', 12, 2)->nullable();
            $t->decimal('counted_card', 12, 2)->nullable();
            $t->decimal('diff_cash', 12, 2)->default(0);
            $t->decimal('diff_card', 12, 2)->default(0);
            $t->string('note', 500)->nullable();
            $t->char('hash', 64);
            $t->string('closed_by_name', 120)->nullable();
            $t->timestamps();
            $t->unique(['partner_account_id', 'kind', 'period_start', 'cashier_name'], 'partner_closings_unique');
        });

        Schema::create('partner_adjustments', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('partner_account_id')->constrained('partner_accounts')->restrictOnDelete();
            $t->foreignId('partner_closing_id')->nullable()->constrained('partner_closings')->restrictOnDelete();
            $t->foreignId('partner_family_id')->nullable()->constrained('partner_families')->restrictOnDelete();
            $t->string('kind', 30); // cash_shortage | cash_overage | card_difference | correction
            $t->decimal('amount', 12, 2);
            $t->string('reason', 500);
            $t->string('reference', 120)->nullable();
            $t->string('created_by_name', 120)->nullable();
            $t->timestamps();
        });

        Schema::create('partner_statement_imports', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('partner_account_id')->constrained('partner_accounts')->restrictOnDelete();
            $t->string('source', 60);
            $t->unsignedInteger('rows_count');
            $t->unsignedInteger('matched');
            $t->json('unmatched');
            $t->char('sha256', 64);
            $t->string('uploaded_by_name', 120)->nullable();
            $t->timestamps();
        });

        Schema::create('partner_tax_estimates', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('partner_account_id')->constrained('partner_accounts')->restrictOnDelete();
            $t->foreignId('partner_family_id')->nullable()->constrained('partner_families')->restrictOnDelete();
            $t->string('kind', 10); // external | expected
            $t->string('label', 160);
            $t->decimal('amount', 14, 2);
            $t->date('month');
            $t->string('created_by_name', 120)->nullable();
            $t->timestamps();
        });

        Schema::create('partner_archive_exports', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('partner_account_id')->constrained('partner_accounts')->restrictOnDelete();
            $t->string('scope', 20);
            $t->date('from');
            $t->date('to');
            $t->unsignedInteger('files');
            $t->unsignedBigInteger('bytes');
            $t->char('sha256', 64);
            $t->string('created_by_name', 120)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        // Refuses to drop recorded closings or adjustments: those are financial records.
        if (Schema::hasTable('partner_closings') && \Illuminate\Support\Facades\DB::table('partner_closings')->exists()) {
            throw new RuntimeException('partner_closings has records; rollback refused.');
        }
        if (Schema::hasTable('partner_adjustments') && \Illuminate\Support\Facades\DB::table('partner_adjustments')->exists()) {
            throw new RuntimeException('partner_adjustments has records; rollback refused.');
        }
        foreach (['partner_archive_exports', 'partner_tax_estimates', 'partner_statement_imports', 'partner_adjustments', 'partner_closings'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('partner_return_items', fn (Blueprint $t) => $t->dropColumn('zad_commission'));
    }
};
