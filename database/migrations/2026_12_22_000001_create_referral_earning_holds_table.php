<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Referral-funded host earnings holds. A row marks part of one host earning (paise) as under review because the coins that
 * paid it came from a referral reward that was reversed (or is under a pending chargeback). Rows never carry money: no
 * wallet balance or ledger entry is written for a hold. Only status and the release fields change after insert.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('referral_earning_holds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('referral_reward_id')->constrained('referral_rewards')->restrictOnDelete();
            $table->foreignId('host_user_id')->constrained('users');
            $table->string('basis', 16);
            $table->foreignId('debit_ledger_entry_id')->constrained('wallet_ledger_entries')->restrictOnDelete();
            $table->foreignId('earning_ledger_entry_id')->constrained('wallet_ledger_entries')->restrictOnDelete();
            $table->unsignedInteger('attributed_coins');
            $table->unsignedBigInteger('held_paise');
            $table->string('status', 12)->default('active');
            $table->timestamp('released_at')->nullable();
            $table->string('release_reason', 32)->nullable();
            $table->foreignId('released_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['referral_reward_id', 'earning_ledger_entry_id', 'basis'], 'referral_earning_holds_unique_earning');
            $table->index(['host_user_id', 'status']);
            $table->index(['referral_reward_id', 'status']);
        });

        // MySQL only: SQLite cannot add CHECK constraints to an existing table. These columns carry no referential action.
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE referral_earning_holds ADD CONSTRAINT referral_earning_holds_held_positive_check CHECK (held_paise > 0)');
            DB::statement('ALTER TABLE referral_earning_holds ADD CONSTRAINT referral_earning_holds_coins_positive_check CHECK (attributed_coins > 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('referral_earning_holds');
    }
};
