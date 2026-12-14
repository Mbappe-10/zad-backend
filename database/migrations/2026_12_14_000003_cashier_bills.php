<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «فواتير المشتريات والمصروفات»: supplier tax invoices and expense receipts, photographed at the shop.
 * A purchase with a valid supplier VAT number feeds the VAT return (input VAT); every bill keeps its photo,
 * who captured it, how, from which device, and the owner's decision. Bills are never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cashier_bills')) {
            Schema::create('cashier_bills', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('store_id')->index();
                $t->string('kind', 10); // purchase | expense
                $t->string('category', 24);
                $t->string('supplier_name', 150)->nullable();
                $t->string('supplier_vat', 15)->nullable();
                $t->string('invoice_number', 60)->nullable();
                $t->timestamp('invoice_at')->index();
                $t->decimal('total', 12, 2);
                $t->decimal('vat_amount', 12, 2)->default(0);
                $t->string('method', 20)->default('cash');
                $t->string('note', 200)->nullable();
                $t->text('qr')->nullable();
                $t->char('qr_hash', 64)->nullable()->index();
                $t->boolean('qr_read')->default(false);
                $t->string('photo_disk', 20)->nullable();
                $t->string('photo_path')->nullable();
                $t->char('photo_sha256', 64)->nullable();
                $t->string('captured_via', 10)->default('camera'); // camera | gallery
                $t->unsignedBigInteger('created_by_staff_id')->nullable();
                $t->string('created_by_name', 80)->nullable();
                $t->unsignedBigInteger('device_id')->nullable();
                $t->json('flags')->nullable();
                $t->string('status', 10)->default('pending')->index(); // pending | approved | rejected
                $t->string('decided_by_name', 80)->nullable();
                $t->timestamp('decided_at')->nullable();
                $t->string('reject_reason', 200)->nullable();
                $t->timestamps();
                $t->index(['store_id', 'invoice_at']);
            });
        }
        if (Schema::hasTable('stores') && ! Schema::hasColumn('stores', 'bills_allow_gallery')) {
            Schema::table('stores', function (Blueprint $t): void {
                $t->boolean('bills_allow_gallery')->default(false);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cashier_bills');
        if (Schema::hasColumn('stores', 'bills_allow_gallery')) {
            Schema::table('stores', function (Blueprint $t): void {
                $t->dropColumn('bills_allow_gallery');
            });
        }
    }
};
