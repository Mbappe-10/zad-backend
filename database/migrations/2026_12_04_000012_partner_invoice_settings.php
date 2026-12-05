<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** «إعدادات الفواتير» of a partner, and each family's own VAT status (unregistered | registered | review). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_accounts', function (Blueprint $t): void {
            $t->string('cr_number', 30)->nullable();
            $t->string('invoice_phone', 30)->nullable();
            $t->string('invoice_address', 200)->nullable();
            $t->string('invoice_thanks', 160)->nullable();
            $t->string('invoice_refund_policy', 300)->nullable();
        });
        Schema::table('partner_families', fn (Blueprint $t) => $t->string('tax_status', 20)->default('unregistered'));
        // Families that already carry a VAT number keep being invoiced as registered.
        DB::table('partner_families')->whereNotNull('vat_number')->where('vat_number', '!=', '')->update(['tax_status' => 'registered']);
    }

    public function down(): void
    {
        Schema::table('partner_families', fn (Blueprint $t) => $t->dropColumn('tax_status'));
        Schema::table('partner_accounts', fn (Blueprint $t) => $t->dropColumn(['cr_number', 'invoice_phone', 'invoice_address', 'invoice_thanks', 'invoice_refund_policy']));
    }
};
