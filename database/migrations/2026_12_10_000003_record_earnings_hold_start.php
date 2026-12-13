<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Host earnings credited before the earnings hold existed count as matured, so current balances do not freeze.
        // Only recorded when earnings already exist; a fresh install holds every earning from the first one.
        if (! Schema::hasTable('coin_revenue_setting_revisions') || ! Schema::hasTable('wallet_ledger_entries')) {
            return;
        }
        if (DB::table('coin_revenue_setting_revisions')->where('setting_key', 'finance.earnings_hold_started_at')->exists()) {
            return;
        }
        $hasEarnings = DB::table('wallet_ledger_entries')
            ->join('wallet_accounts', 'wallet_accounts.id', '=', 'wallet_ledger_entries.wallet_account_id')
            ->where('wallet_accounts.asset_type', 'earnings')->exists();
        if (! $hasEarnings) {
            return;
        }

        DB::table('coin_revenue_setting_revisions')->insert([
            'setting_key' => 'finance.earnings_hold_started_at',
            'category' => 'host_commission',
            'setting_value' => now()->toIso8601String(),
            'data_type' => 'string',
            'effective_from' => now(),
            'is_active' => true,
            'updated_by_admin_id' => null,
            'change_reason' => 'Earnings hold introduced: earnings credited before this moment count as matured.',
            'created_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('coin_revenue_setting_revisions')->where('setting_key', 'finance.earnings_hold_started_at')->delete();
    }
};
