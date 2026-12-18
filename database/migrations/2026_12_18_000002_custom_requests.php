<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «على كيفك»: a customer asks for something that is not on the menu; families answer with
 * price cards in a chat; the accepted card becomes a normal order paid through the usual gateway.
 * Nothing here is ever hard-deleted: requests, offers and messages are the record of the deal.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('custom_requests')) {
            Schema::create('custom_requests', function (Blueprint $table): void {
                $table->id();
                $table->string('number', 32)->unique();
                $table->string('guest_session_id', 36)->index();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->string('contact_phone', 20);
                $table->text('description');
                $table->string('voice_url', 600)->nullable();
                $table->unsignedSmallInteger('voice_seconds')->nullable();
                $table->string('image_url', 600)->nullable();
                $table->timestamp('delivery_at');
                $table->decimal('budget_min', 10, 2);
                $table->decimal('budget_max', 10, 2);
                $table->decimal('latitude', 10, 7);
                $table->decimal('longitude', 10, 7);
                $table->json('address')->nullable();
                $table->foreignId('city_id')->nullable()->constrained()->nullOnDelete();
                // Sent from one store's page; null = an open request to the nearest families.
                $table->foreignId('target_store_id')->nullable()->constrained('stores')->nullOnDelete();
                $table->string('status', 20)->default('open')->index(); // open, agreed, paid, expired, cancelled, closed
                $table->timestamp('expires_at')->nullable()->index();
                $table->unsignedBigInteger('accepted_offer_id')->nullable();
                $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
                $table->string('closed_reason', 300)->nullable();
                $table->foreignId('closed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('custom_request_stores')) {
            Schema::create('custom_request_stores', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('custom_request_id')->constrained()->cascadeOnDelete();
                $table->foreignId('store_id')->constrained()->cascadeOnDelete();
                // invited, offered, declined, chosen, lost, removed
                $table->string('status', 20)->default('invited')->index();
                $table->string('decline_reason', 300)->nullable();
                $table->decimal('distance_km', 8, 2)->nullable();
                $table->string('added_by', 20)->default('system'); // system, customer, admin
                $table->foreignId('added_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('removed_reason', 300)->nullable();
                $table->timestamp('customer_read_at')->nullable();
                $table->timestamp('family_read_at')->nullable();
                $table->timestamps();
                $table->unique(['custom_request_id', 'store_id']);
            });
        }

        if (! Schema::hasTable('custom_offers')) {
            Schema::create('custom_offers', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('custom_request_id')->constrained()->cascadeOnDelete();
                $table->foreignId('store_id')->constrained()->cascadeOnDelete();
                $table->decimal('price', 10, 2);
                $table->string('note', 300)->nullable();
                // active, superseded, accepted, expired, withdrawn
                $table->string('status', 20)->default('active')->index();
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('accepted_at')->nullable();
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('custom_messages')) {
            Schema::create('custom_messages', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('custom_request_id')->constrained()->cascadeOnDelete();
                // The family's thread; null = a note to every thread (system/admin).
                $table->foreignId('store_id')->nullable()->constrained()->nullOnDelete();
                $table->string('sender_role', 20); // customer, family, system, admin
                $table->string('kind', 20)->default('text'); // text, voice, counter, offer, invoice, system
                $table->string('body', 600)->nullable();
                $table->decimal('amount', 10, 2)->nullable();
                $table->string('voice_url', 600)->nullable();
                $table->unsignedSmallInteger('voice_seconds')->nullable();
                $table->unsignedBigInteger('offer_id')->nullable();
                $table->foreignId('sender_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index(['custom_request_id', 'store_id', 'id']);
            });
        }

        if (Schema::hasTable('orders') && ! Schema::hasColumn('orders', 'custom_request_id')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->unsignedBigInteger('custom_request_id')->nullable()->index();
            });
        }

        if (Schema::hasTable('stores') && ! Schema::hasColumn('stores', 'custom_orders')) {
            Schema::table('stores', function (Blueprint $table): void {
                // {enabled, open_requests, min_amount, min_notice_minutes, daily_limit}; null = defaults (on).
                $table->json('custom_orders')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('stores', 'custom_orders')) {
            Schema::table('stores', fn (Blueprint $table) => $table->dropColumn('custom_orders'));
        }
        if (Schema::hasColumn('orders', 'custom_request_id')) {
            Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('custom_request_id'));
        }
        Schema::dropIfExists('custom_messages');
        Schema::dropIfExists('custom_offers');
        Schema::dropIfExists('custom_request_stores');
        Schema::dropIfExists('custom_requests');
    }
};
