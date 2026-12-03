<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A partner's families sell through it: the family's products (always tied to the family),
 * supply requests the partner's stock keeper receives (accepted / rejected with a reason),
 * and agency sales — one invoice per family, the family as seller and the partner as agent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_families', function (Blueprint $table): void {
            $table->string('vat_number', 15)->nullable();
        });

        Schema::create('partner_family_products', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_account_id')->constrained('partner_accounts')->cascadeOnDelete();
            $table->foreignId('partner_family_id')->constrained('partner_families')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('description', 600)->nullable();
            $table->decimal('price', 10, 2);
            $table->text('image')->nullable(); // data URL from the family
            $table->unsignedInteger('stock')->default(0);
            $table->boolean('is_active')->default(true);
            $table->string('created_by', 10)->default('family'); // family | partner
            $table->timestamps();
            $table->index(['partner_account_id', 'partner_family_id']);
        });

        Schema::create('partner_supply_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_account_id')->constrained('partner_accounts')->cascadeOnDelete();
            $table->foreignId('partner_family_id')->constrained('partner_families')->cascadeOnDelete();
            $table->string('number', 30)->unique();
            $table->string('status', 20)->default('pending'); // pending | received | rejected
            $table->string('note', 300)->nullable();
            $table->string('reject_reason', 300)->nullable();
            $table->timestamp('received_at')->nullable();
            $table->unsignedBigInteger('received_by')->nullable();
            $table->timestamps();
            $table->index(['partner_account_id', 'status']);
        });

        Schema::create('partner_supply_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_supply_request_id')->constrained('partner_supply_requests')->cascadeOnDelete();
            $table->foreignId('partner_family_product_id')->constrained('partner_family_products')->cascadeOnDelete();
            $table->unsignedInteger('qty_sent');
            $table->unsignedInteger('qty_accepted')->nullable();
            $table->unsignedInteger('qty_rejected')->nullable();
            $table->string('reject_reason', 200)->nullable();
            $table->date('expires_on')->nullable();
            $table->timestamps();
        });

        Schema::create('partner_sales', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_account_id')->constrained('partner_accounts')->cascadeOnDelete();
            $table->foreignId('partner_family_id')->constrained('partner_families')->cascadeOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('invoice_number', 40)->unique();
            $table->string('contract_number', 40);
            $table->json('seller');  // family: name, store, FL number, VAT number
            $table->json('agent');   // partner: name, unified number, logo
            $table->decimal('subtotal', 12, 2);
            $table->decimal('vat', 12, 2)->default(0);
            $table->decimal('total', 12, 2);
            $table->string('payment_method', 20);
            $table->string('cashier_name', 80)->nullable();
            $table->unsignedBigInteger('cashier_user_id')->nullable();
            $table->text('qr')->nullable(); // ZATCA TLV, only when the family has a VAT number
            $table->timestamps();
            $table->unique(['partner_account_id', 'sequence']);
            $table->index(['partner_account_id', 'partner_family_id']);
        });

        Schema::create('partner_sale_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_sale_id')->constrained('partner_sales')->cascadeOnDelete();
            $table->foreignId('partner_family_product_id')->nullable()->constrained('partner_family_products')->nullOnDelete();
            $table->string('name', 120);
            $table->unsignedInteger('qty');
            $table->decimal('unit_price', 10, 2);
            $table->decimal('line_total', 12, 2);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_sale_items');
        Schema::dropIfExists('partner_sales');
        Schema::dropIfExists('partner_supply_items');
        Schema::dropIfExists('partner_supply_requests');
        Schema::dropIfExists('partner_family_products');
        Schema::table('partner_families', fn (Blueprint $t) => $t->dropColumn('vat_number'));
    }
};
