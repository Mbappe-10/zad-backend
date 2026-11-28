<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cashier Zad Pro: customer loyalty by phone number (stamps or points, the merchant
 * chooses), staff attendance recorded when they open the cashier, and expenses for
 * the monthly net profit.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('cashier_loyalty_programs')) {
            Schema::create('cashier_loyalty_programs', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('store_id')->unique();
                $table->boolean('active')->default(false);
                $table->string('mode', 10)->default('stamps'); // stamps | points
                $table->unsignedSmallInteger('stamps_required')->default(10);
                $table->decimal('stamp_reward_value', 10, 2)->default(10);
                $table->decimal('stamp_min_total', 10, 2)->default(0);
                $table->decimal('points_per_riyal', 8, 3)->default(1);
                $table->decimal('point_value', 8, 4)->default(0.05);
                $table->unsignedInteger('min_redeem_points')->default(100);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('cashier_loyalty_members')) {
            Schema::create('cashier_loyalty_members', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->string('phone', 15); // 9665XXXXXXXX
                $table->string('name', 80)->nullable();
                $table->unsignedInteger('stamps')->default(0);
                $table->unsignedInteger('points')->default(0);
                $table->unsignedInteger('visits')->default(0);
                $table->decimal('total_spent', 12, 2)->default(0);
                $table->unsignedInteger('rewards_used')->default(0);
                $table->timestamp('last_visit_at')->nullable();
                $table->timestamps();
                $table->unique(['store_id', 'phone']);
            });
        }

        if (! Schema::hasTable('cashier_loyalty_moves')) {
            Schema::create('cashier_loyalty_moves', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('store_id')->index();
                $table->unsignedBigInteger('member_id')->index();
                $table->unsignedBigInteger('sale_receipt_id')->nullable()->index();
                $table->string('kind', 10); // earn | redeem
                $table->integer('stamps')->default(0);
                $table->integer('points')->default(0);
                $table->decimal('amount', 10, 2)->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('cashier_attendance')) {
            Schema::create('cashier_attendance', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->unsignedBigInteger('staff_id');
                $table->unsignedBigInteger('device_id')->nullable();
                $table->string('source', 10)->default('device'); // device | account
                $table->timestamp('check_in_at');
                $table->timestamp('check_out_at')->nullable();
                $table->string('check_out_by', 10)->nullable(); // lock | shift | auto
                $table->timestamps();
                $table->index(['store_id', 'check_in_at']);
                $table->index(['staff_id', 'check_out_at']);
            });
        }

        if (! Schema::hasTable('cashier_expenses')) {
            Schema::create('cashier_expenses', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->string('category', 20); // rent | salaries | utilities | supplies | marketing | transport | maintenance | other
                $table->decimal('amount', 12, 2);
                $table->date('spent_on');
                $table->string('method', 20)->default('cash');
                $table->string('note', 200)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->index(['store_id', 'spent_on']);
            });
        }
    }

    public function down(): void
    {
        foreach (['cashier_expenses', 'cashier_attendance', 'cashier_loyalty_moves', 'cashier_loyalty_members', 'cashier_loyalty_programs'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
