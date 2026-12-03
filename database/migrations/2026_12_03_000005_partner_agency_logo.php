<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The partner's logo on its agency contract (its own, next to its own stamp; nothing of Zad). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_agency_templates', function (Blueprint $table): void {
            $table->text('logo')->nullable(); // data URL
        });
        Schema::table('partner_agency_signatures', function (Blueprint $table): void {
            $table->text('logo')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('partner_agency_signatures', fn (Blueprint $t) => $t->dropColumn('logo'));
        Schema::table('partner_agency_templates', fn (Blueprint $t) => $t->dropColumn('logo'));
    }
};
