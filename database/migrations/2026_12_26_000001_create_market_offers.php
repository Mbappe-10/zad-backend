<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Market messages and automatic offers. Everything is installed switched off; the owner turns it on. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_offers', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 20);
            $table->string('title', 80);
            $table->string('subtitle', 120)->nullable();
            $table->string('details', 240)->nullable();
            $table->decimal('min_subtotal', 10, 2)->default(0);
            $table->unsignedSmallInteger('min_items')->default(0);
            $table->decimal('percent', 5, 2)->nullable();
            $table->decimal('max_cost', 10, 2)->default(0);
            $table->json('days')->nullable();
            $table->boolean('first_order_only')->default(false);
            $table->unsignedInteger('max_orders')->nullable();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->boolean('is_active')->default(false)->index();
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('market_message_settings', function (Blueprint $table): void {
            $table->id();
            $table->boolean('enabled')->default(false);
            $table->unsignedSmallInteger('first_seconds')->default(1);
            $table->unsignedSmallInteger('page_seconds')->default(4);
            $table->unsignedSmallInteger('stay_seconds')->default(5);
            $table->unsignedSmallInteger('every_seconds')->default(30);
            $table->json('pages')->nullable();
            $table->decimal('gateway_fee', 8, 2)->default(1.50);
            $table->timestamps();
        });

        $now = now();
        DB::table('market_message_settings')->insert([
            'pages' => json_encode(['home', 'stores', 'reels', 'cart', 'payment']), 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('market_offers')->insert([
            ['kind' => 'delivery', 'title' => 'التوصيل علينا لين 15 ريال', 'subtitle' => 'لما تطلب بـ150 ريال', 'details' => 'لو توصيلك 20 ريال، تدفع 5 بس.',
                'min_subtotal' => 150, 'min_items' => 0, 'max_cost' => 15, 'max_orders' => 100, 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['kind' => 'cheapest', 'title' => 'خذ 4، والأرخص علينا', 'subtitle' => 'من 120 ريال، لين 14 ريال', 'details' => 'أضف 4 حبات أو أكثر، وننزّل سعر أرخص حبة لين 14 ريال.',
                'min_subtotal' => 120, 'min_items' => 4, 'max_cost' => 14, 'max_orders' => 100, 'sort_order' => 2, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('market_offers');
        Schema::dropIfExists('market_message_settings');
    }
};
