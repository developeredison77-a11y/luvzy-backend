<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Round 3, additive and re-runnable.
 *
 * 1. referral_earning_holds.host_user_id loses its foreign key (the index stays). An insert under that FK takes a shared
 *    lock on users[host] after the wallets are locked, which cycles with call billing and withdrawal create (users first,
 *    then wallets). The host id is always a real user; the hold engine only writes it for a host whose earning exists.
 * 2. wallet_ledger_entries gets (wallet_account_id, id) for the ledger walks.
 * 3. withdrawal_payout_details gets nullable, indexed account and bank fingerprints, written at snapshot time.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('referral_earning_holds')) {
            foreach (Schema::getForeignKeys('referral_earning_holds') as $foreignKey) {
                if (($foreignKey['columns'] ?? []) === ['host_user_id']) {
                    Schema::table('referral_earning_holds', function (Blueprint $table) use ($foreignKey): void {
                        $table->dropForeign($foreignKey['name'] ?? ['host_user_id']);
                    });
                    break;
                }
            }
            if (! Schema::hasIndex('referral_earning_holds', ['host_user_id', 'status'])) {
                Schema::table('referral_earning_holds', function (Blueprint $table): void {
                    $table->index(['host_user_id', 'status']);
                });
            }
        }

        if (Schema::hasTable('wallet_ledger_entries') && ! Schema::hasIndex('wallet_ledger_entries', ['wallet_account_id', 'id'])) {
            Schema::table('wallet_ledger_entries', function (Blueprint $table): void {
                $table->index(['wallet_account_id', 'id'], 'wle_wallet_account_id_id_idx');
            });
        }

        if (Schema::hasTable('withdrawal_payout_details')) {
            if (! Schema::hasColumn('withdrawal_payout_details', 'account_fingerprint')) {
                Schema::table('withdrawal_payout_details', function (Blueprint $table): void {
                    $table->string('account_fingerprint', 64)->nullable()->index('wpd_account_fingerprint_idx');
                });
            }
            if (! Schema::hasColumn('withdrawal_payout_details', 'bank_fingerprint')) {
                Schema::table('withdrawal_payout_details', function (Blueprint $table): void {
                    $table->string('bank_fingerprint', 64)->nullable()->index('wpd_bank_fingerprint_idx');
                });
            }
        }
    }

    public function down(): void
    {
        // Additive migration: the dropped foreign key is not restored (it is the lock-order defect). The new indexes and
        // columns are left in place; dropping them could only lose data.
    }
};
