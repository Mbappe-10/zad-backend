<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «صفحة المؤسس»: the founder's photo, story and accounts, beside the store. Optional and off until the store turns it on. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table): void {
            if (! Schema::hasColumn('stores', 'founder_page')) {
                $table->json('founder_page')->nullable();
            }
            if (! Schema::hasColumn('stores', 'founder_page_granted_until')) {
                $table->timestamp('founder_page_granted_until')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table): void {
            $table->dropColumn(['founder_page', 'founder_page_granted_until']);
        });
    }
};
