<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** «زاد AI» in the owner's dashboard: what needs him, shops worth calling, and news he chose. Installed off. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_settings', function (Blueprint $table): void {
            $table->id();
            $table->boolean('enabled')->default(false);
            $table->boolean('morning_report')->default(false);
            $table->json('feeds')->nullable(); // Google Alerts RSS addresses
            $table->timestamp('news_read_at')->nullable();
            $table->timestamps();
        });
        DB::table('company_settings')->insert(['feeds' => '[]', 'created_at' => now(), 'updated_at' => now()]);

        Schema::create('company_findings', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 120)->unique();
            $table->string('department', 24);
            $table->string('severity', 10); // high | medium | low
            $table->string('title', 200);
            $table->string('detail', 500);
            $table->string('action', 300);
            $table->string('url', 120)->nullable();
            $table->json('facts');
            $table->string('status', 12)->default('open')->index(); // open | approved | dismissed | done
            $table->boolean('useful')->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('task_id')->nullable()->constrained('digital_employee_tasks')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });

        Schema::create('company_leads', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 12); // partner | cashier | system
            $table->string('name', 160);
            $table->string('area', 120)->nullable();
            $table->string('phone', 20)->unique(); // no phone, no lead
            $table->string('phone_state', 12)->default('source'); // source | answered | silent | wrong
            $table->string('reason', 600);
            $table->string('message', 1500)->nullable();
            $table->string('risks', 600)->nullable();
            $table->string('hours', 200)->nullable();
            $table->string('source', 400)->nullable();
            $table->date('checked_on')->nullable();
            $table->string('status', 12)->default('new')->index(); // new | contacted | interested | rejected
            $table->timestamp('contacted_at')->nullable();
            $table->string('contact_name', 120)->nullable();
            $table->string('current_system', 160)->nullable();
            $table->string('visit_note', 1000)->nullable();
            $table->timestamps();
        });

        Schema::create('company_news', function (Blueprint $table): void {
            $table->id();
            $table->string('hash', 64)->unique();
            $table->string('topic', 160)->nullable();
            $table->string('title', 300);
            $table->string('url', 1000);
            $table->timestamp('published_at')->nullable();
            $table->timestamp('hidden_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['company_news', 'company_leads', 'company_findings', 'company_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
