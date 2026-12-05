<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The look of the partner's dashboard (one of 8 fixed themes). Adds one column; nothing else changes.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('partner_accounts', 'dashboard_theme')) {
            Schema::table('partner_accounts', function (Blueprint $t) {
                $t->string('dashboard_theme', 20)->default('navy');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('partner_accounts', 'dashboard_theme')) {
            Schema::table('partner_accounts', fn (Blueprint $t) => $t->dropColumn('dashboard_theme'));
        }
    }
};
