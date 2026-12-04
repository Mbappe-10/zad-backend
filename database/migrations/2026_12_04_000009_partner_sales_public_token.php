<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Agency invoices get a public link (and QR) like sale receipts: the customer keeps the invoice on its phone. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_sales', fn (Blueprint $t) => $t->string('public_token', 40)->nullable()->unique());
        DB::table('partner_sales')->whereNull('public_token')->orderBy('id')->select('id')->chunkById(500, function ($rows): void {
            foreach ($rows as $r) {
                DB::table('partner_sales')->where('id', $r->id)->update(['public_token' => Str::random(40)]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('partner_sales', function (Blueprint $t): void {
            $t->dropUnique(['public_token']);
            $t->dropColumn('public_token');
        });
    }
};
