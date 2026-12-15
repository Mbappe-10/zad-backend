<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'calories')) {
            Schema::table('products', function (Blueprint $table) {
                $table->unsignedSmallInteger('calories')->nullable();
            });
        }
        // Hot and cold drinks, for the standalone cashier only (hidden from the market's categories).
        foreach ([
            ['cashier-hot-drinks', 'مشروبات ساخنة', 'Hot Beverages', 2],
            ['cashier-cold-drinks', 'مشروبات باردة', 'Cold Beverages', 3],
        ] as [$slug, $ar, $en, $order]) {
            if (! DB::table('categories')->where('slug', $slug)->exists()) {
                DB::table('categories')->insert([
                    'name_ar' => $ar, 'name_en' => $en, 'slug' => $slug, 'image_path' => 'icon:drinks',
                    'sort_order' => $order, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('categories')->whereIn('slug', ['cashier-hot-drinks', 'cashier-cold-drinks'])->delete();
        if (Schema::hasColumn('products', 'calories')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('calories');
            });
        }
    }
};
