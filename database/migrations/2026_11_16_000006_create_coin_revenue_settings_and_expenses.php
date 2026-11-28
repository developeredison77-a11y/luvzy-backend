<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coin_revenue_setting_revisions', function (Blueprint $table): void {
            $table->id();
            $table->string('setting_key', 120)->index();
            $table->string('category', 40)->index();
            $table->longText('setting_value')->nullable();
            $table->string('data_type', 24);
            $table->timestamp('effective_from')->index();
            $table->boolean('is_active')->default(true);
            $table->foreignId('updated_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->text('change_reason');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['setting_key', 'effective_from', 'id'], 'coin_rev_setting_effective_idx');
        });

        Schema::create('operational_expenses', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('idempotency_key', 36)->unique();
            $table->string('category', 32)->index();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency_code', 3)->default('INR');
            $table->string('recurrence', 16)->default('one_time');
            $table->date('period_start');
            $table->date('period_end')->nullable();
            $table->text('description')->nullable();
            $table->string('payment_status', 16)->default('planned')->index();
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('created_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamps();
            $table->index(['category', 'period_start', 'period_end']);
        });
    }

    public function down(): void
    {
        $hasFinancialHistory = (Schema::hasTable('coin_revenue_setting_revisions') && DB::table('coin_revenue_setting_revisions')->exists())
            || (Schema::hasTable('operational_expenses') && DB::table('operational_expenses')->exists());
        if ($hasFinancialHistory) {
            throw new RuntimeException('Coin setting and operating expense history is financial audit data; export and archive it before removing these tables.');
        }

        Schema::dropIfExists('operational_expenses');
        Schema::dropIfExists('coin_revenue_setting_revisions');
    }
};
