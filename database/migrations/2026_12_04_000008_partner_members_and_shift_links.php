<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * - Partner members: an accountant (reads, closes, adjusts, imports) or a financial reviewer (reads only),
 *   added by the partner owner by Google email. Revoked members keep their row (audit trail).
 * - The cashier shift a partner sale / credit note was made in, and the shift a closing closes.
 * Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_members', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('partner_account_id')->constrained('partner_accounts')->restrictOnDelete();
            $t->string('email', 191);
            $t->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $t->string('role', 20); // accountant | auditor
            $t->string('status', 20)->default('active'); // active | revoked
            $t->string('added_by_name', 120)->nullable();
            $t->timestamp('accepted_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
            $t->index(['email', 'status']);
        });
        foreach (['partner_sales', 'partner_returns', 'partner_closings'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->unsignedBigInteger('cashier_shift_id')->nullable()->index());
        }
    }

    public function down(): void
    {
        if (DB::table('partner_members')->exists()) {
            throw new RuntimeException('partner_members has records; rollback refused.');
        }
        foreach (['partner_sales', 'partner_returns', 'partner_closings'] as $table) {
            Schema::table($table, function (Blueprint $t): void {
                $t->dropIndex(['cashier_shift_id']);
                $t->dropColumn('cashier_shift_id');
            });
        }
        Schema::dropIfExists('partner_members');
    }
};
