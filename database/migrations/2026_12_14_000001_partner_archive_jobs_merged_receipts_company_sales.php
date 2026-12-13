<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Archives are built in the background and kept as files (R2) for a limited time; the records stay in the database.
        if (! Schema::hasTable('partner_archive_jobs')) {
            Schema::create('partner_archive_jobs', function (Blueprint $t): void {
                $t->id();
                $t->foreignId('partner_account_id')->constrained('partner_accounts')->cascadeOnDelete();
                $t->string('scope', 12);              // month | quarter | half | year
                $t->date('from');
                $t->date('to');
                $t->json('parts')->nullable();
                $t->boolean('auto')->default(false);  // the quarterly archive the system prepares by itself
                $t->string('status', 12)->default('queued'); // queued | running | ready | failed | expired
                $t->unsignedTinyInteger('progress')->default(0);
                $t->string('stage', 160)->nullable();
                $t->string('disk', 40)->nullable();
                $t->string('path', 300)->nullable();
                $t->string('file_name', 160)->nullable();
                $t->unsignedInteger('files')->default(0);
                $t->unsignedBigInteger('bytes')->default(0);
                $t->string('sha256', 64)->nullable();
                $t->text('error')->nullable();
                $t->string('requested_by_name', 120)->nullable();
                $t->timestamp('started_at')->nullable();
                $t->timestamp('finished_at')->nullable();
                $t->timestamp('expires_at')->nullable();
                $t->timestamp('first_downloaded_at')->nullable();
                $t->timestamp('last_downloaded_at')->nullable();
                $t->string('last_downloaded_by', 120)->nullable();
                $t->unsignedInteger('download_count')->default(0);
                $t->timestamps();
                $t->index(['status', 'id']);
                $t->index(['partner_account_id', 'auto', 'from', 'to']);
            });
        }

        // The customer's one receipt for several families' invoices. Not a tax document; never in the archive.
        if (! Schema::hasTable('partner_merged_receipts')) {
            Schema::create('partner_merged_receipts', function (Blueprint $t): void {
                $t->id();
                $t->foreignId('partner_account_id')->constrained('partner_accounts')->cascadeOnDelete();
                $t->unsignedBigInteger('store_id')->nullable();
                $t->unsignedInteger('sequence');
                $t->string('number', 40)->unique();
                $t->string('public_token', 40)->unique();
                $t->json('sale_ids');
                $t->decimal('total', 12, 2);
                $t->string('payment_method', 20);
                $t->string('customer_phone', 20)->nullable();
                $t->string('customer_name', 120)->nullable();
                $t->string('cashier_name', 120)->nullable();
                $t->unsignedBigInteger('cashier_user_id')->nullable();
                $t->timestamps();
                $t->unique(['partner_account_id', 'sequence']);
                $t->index(['partner_account_id', 'created_at']);
            });
        }

        if (Schema::hasTable('partner_sales')) {
            Schema::table('partner_sales', function (Blueprint $t): void {
                if (! Schema::hasColumn('partner_sales', 'customer_phone')) {
                    $t->string('customer_phone', 20)->nullable();
                    $t->string('customer_name', 120)->nullable();
                    $t->string('customer_vat_number', 15)->nullable();
                }
                if (! Schema::hasColumn('partner_sales', 'merged_receipt_id')) {
                    $t->unsignedBigInteger('merged_receipt_id')->nullable()->index();
                }
                if (! Schema::hasColumn('partner_sales', 'sale_kind')) {
                    // agency: sold to a customer for the family. supply_to_partner: the family supplied the partner,
                    // who resold it under its own name and VAT number (company invoice, resale_receipt_id).
                    $t->string('sale_kind', 20)->default('agency');
                    $t->unsignedBigInteger('resale_receipt_id')->nullable()->index();
                }
            });
        }

        if (Schema::hasTable('partner_accounts') && ! Schema::hasColumn('partner_accounts', 'merged_return_minutes')) {
            Schema::table('partner_accounts', fn (Blueprint $t) => $t->unsignedSmallInteger('merged_return_minutes')->default(20));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_merged_receipts');
        Schema::dropIfExists('partner_archive_jobs');
        if (Schema::hasColumn('partner_sales', 'customer_phone')) {
            Schema::table('partner_sales', fn (Blueprint $t) => $t->dropColumn(['customer_phone', 'customer_name', 'customer_vat_number',
                'merged_receipt_id', 'sale_kind', 'resale_receipt_id']));
        }
        if (Schema::hasColumn('partner_accounts', 'merged_return_minutes')) {
            Schema::table('partner_accounts', fn (Blueprint $t) => $t->dropColumn('merged_return_minutes'));
        }
    }
};
