<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «سلتك تنتظرك»: one reminder for a customer who left the cart. Installed switched off; the owner turns it on. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('market_message_settings', function (Blueprint $table): void {
            $table->boolean('cart_enabled')->default(false);
            $table->unsignedSmallInteger('cart_after_minutes')->default(60);
            $table->unsignedSmallInteger('cart_every_days')->default(30);
            $table->unsignedTinyInteger('cart_from_hour')->default(10);
            $table->unsignedTinyInteger('cart_to_hour')->default(21);
            $table->string('cart_title', 80)->default('سلتك لسه تنتظرك');
            $table->string('cart_body', 160)->default('طلبك من {store} محفوظ في السلة. كمّله متى ما ناسبك.');
            $table->boolean('cart_offer_enabled')->default(false);
            $table->string('cart_offer_text', 160)->default('ولو طلبك {min} ريال أو أكثر، التوصيل علينا لين {cap} ريال. العرض لك {days} أيام.');
            $table->decimal('cart_min_subtotal', 10, 2)->default(150);
            $table->decimal('cart_delivery_cap', 8, 2)->default(19);
            $table->unsignedTinyInteger('cart_offer_days')->default(3);
        });

        // The cart itself lives on the phone; this is only what a reminder needs, for a week at most.
        Schema::create('cart_snapshots', function (Blueprint $table): void {
            $table->id();
            // Who gets the reminder: user:12 or guest:uuid. Orders know only the phone's guest session.
            $table->string('actor_key', 60)->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('guest_session_id', 36)->nullable()->index();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->decimal('subtotal', 10, 2);
            $table->char('contents_hash', 64);
            $table->timestamp('changed_at')->index();
            $table->timestamps();
        });

        Schema::create('cart_reminders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->string('guest_session_id', 36)->nullable()->index();
            $table->foreignId('store_id')->nullable()->constrained('stores')->nullOnDelete();
            $table->decimal('subtotal', 10, 2);
            $table->decimal('offer_min', 10, 2)->nullable();
            $table->decimal('offer_cap', 8, 2)->nullable();
            $table->timestamp('offer_until')->nullable();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->timestamp('sent_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cart_reminders');
        Schema::dropIfExists('cart_snapshots');
        Schema::table('market_message_settings', fn (Blueprint $table) => $table->dropColumn([
            'cart_enabled', 'cart_after_minutes', 'cart_every_days', 'cart_from_hour', 'cart_to_hour', 'cart_title', 'cart_body',
            'cart_offer_enabled', 'cart_offer_text', 'cart_min_subtotal', 'cart_delivery_cap', 'cart_offer_days',
        ]));
    }
};
