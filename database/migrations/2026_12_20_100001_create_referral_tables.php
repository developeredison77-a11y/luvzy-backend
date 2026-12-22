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
        Schema::create('referral_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->boolean('rewards_enabled')->default(true);
            $table->unsignedInteger('threshold_minor')->default(50000);
            $table->unsignedInteger('reward_coins')->default(500);
            $table->unsignedSmallInteger('monthly_cap')->default(20);
            $table->unsignedInteger('lifetime_cap')->nullable();
            $table->boolean('hold_on_strong_risk')->default(true);
            $table->foreignId('updated_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamps();
        });

        DB::table('referral_settings')->insert([
            'id' => 1,
            'rewards_enabled' => true,
            'threshold_minor' => 50000,
            'reward_coins' => 500,
            'monthly_cap' => 20,
            'lifetime_cap' => null,
            'hold_on_strong_risk' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::create('referral_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained();
            $table->char('code', 8)->unique();
            $table->boolean('is_active')->default(true);
            $table->string('disabled_reason', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('referrals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('referral_code_id')->constrained('referral_codes')->restrictOnDelete();
            $table->foreignId('referrer_user_id')->constrained('users');
            $table->foreignId('referred_user_id')->unique()->constrained('users');
            $table->string('referrer_account_type', 8);
            $table->string('referred_account_type', 8);
            $table->string('source', 8);
            $table->string('status', 16)->default('pending');
            $table->unsignedBigInteger('qualifying_minor')->default(0);
            $table->unsignedBigInteger('retained_minor')->default(0);
            $table->timestamp('qualified_at')->nullable();
            $table->string('risk_level', 8)->default('none');
            $table->json('risk_flags')->nullable();
            $table->boolean('suspicious')->default(false);
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamp('last_evaluated_at')->nullable();
            $table->timestamps();
            $table->index(['referrer_user_id', 'created_at']);
            $table->index(['status', 'suspicious']);
            $table->index('qualified_at');
        });

        Schema::create('referral_rewards', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('referral_id')->unique()->constrained('referrals');
            $table->foreignId('referrer_user_id')->constrained('users');
            $table->unsignedInteger('coins');
            $table->unsignedBigInteger('threshold_minor');
            $table->unsignedBigInteger('qualifying_minor');
            $table->string('status', 16);
            $table->json('hold_reasons')->nullable();
            $table->foreignId('credit_ledger_entry_id')->nullable()->constrained('wallet_ledger_entries')->nullOnDelete();
            $table->timestamp('credited_at')->nullable()->index();
            $table->foreignId('approved_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->foreignId('reversal_ledger_entry_id')->nullable()->constrained('wallet_ledger_entries')->nullOnDelete();
            $table->unsignedInteger('reversed_units')->default(0);
            $table->unsignedInteger('reversal_shortfall')->default(0);
            $table->string('reversal_reason', 24)->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->string('case_status', 12)->default('none');
            $table->string('case_reason', 24)->nullable();
            $table->timestamp('case_resolved_at')->nullable();
            $table->foreignId('case_resolved_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamps();
            $table->index(['referrer_user_id', 'status', 'credited_at']);
            $table->index('status');
            $table->index('case_status');
        });

        Schema::create('referral_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('referral_id')->constrained('referrals');
            $table->foreignId('referral_reward_id')->nullable()->constrained('referral_rewards');
            $table->string('type', 32);
            $table->foreignId('actor_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->json('data')->nullable();
            $table->text('note')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['referral_id', 'created_at']);
        });

        Schema::create('user_risk_signals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->char('value_hmac', 64);
            $table->foreignId('coin_purchase_id')->nullable()->constrained('coin_purchases')->nullOnDelete();
            $table->timestamp('first_seen_at')->useCurrent();
            $table->timestamp('last_seen_at')->useCurrent();
            $table->unique(['user_id', 'kind', 'value_hmac']);
            $table->index(['kind', 'value_hmac']);
        });

        // MySQL only: SQLite cannot add CHECK constraints to an existing table. The columns involved carry no
        // referential action, which MySQL requires for CHECKs on columns (error 3823 otherwise).
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE referrals ADD CONSTRAINT referrals_distinct_users_check CHECK (referrer_user_id <> referred_user_id)');
            DB::statement('ALTER TABLE referral_rewards ADD CONSTRAINT referral_rewards_reversal_within_coins_check CHECK (reversed_units + reversal_shortfall <= coins)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_risk_signals');
        Schema::dropIfExists('referral_events');
        Schema::dropIfExists('referral_rewards');
        Schema::dropIfExists('referrals');
        Schema::dropIfExists('referral_codes');
        Schema::dropIfExists('referral_settings');
    }
};
