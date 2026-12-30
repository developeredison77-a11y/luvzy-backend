<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Admin\WalletReconciliationService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class WalletReconciliationRecheckTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_real_mismatch_is_still_reported(): void
    {
        $wallet = $this->wallet();
        DB::table('wallet_accounts')->where('id', $wallet->id)->update(['balance_units' => 42]);

        $mismatches = app(WalletReconciliationService::class)->mismatches();

        $this->assertSame([[
            'walletId' => $wallet->id,
            'assetType' => 'earnings',
            'projected' => 42,
            'ledger' => 0,
        ]], $mismatches);
        $this->assertSame(42, (int) DB::table('wallet_accounts')->where('id', $wallet->id)->value('balance_units'));
    }

    public function test_a_transient_mismatch_fixed_between_scan_and_recheck_is_not_reported(): void
    {
        $wallet = $this->wallet();
        DB::table('wallet_accounts')->where('id', $wallet->id)->update(['balance_units' => 42]);

        DB::listen(function ($query) use ($wallet): void {
            static $fixed = false;
            if ($fixed || ! str_contains(strtolower($query->sql), 'wallet_ledger_entries') || ! str_contains(strtolower($query->sql), 'ledger_balance')) {
                return;
            }
            $fixed = true;
            DB::table('wallet_ledger_entries')->insert([
                'wallet_account_id' => $wallet->id,
                'direction' => 'credit',
                'units' => 42,
                'balance_after' => 42,
                'idempotency_key' => (string) Str::uuid(),
                'reason' => 'Transient scan lag fixed before the recheck.',
            ]);
        });

        $mismatches = app(WalletReconciliationService::class)->mismatches();

        $this->assertSame([], $mismatches);
        $this->assertSame(1, WalletLedgerEntry::query()->where('wallet_account_id', $wallet->id)->count());
        $this->assertSame(42, (int) $wallet->fresh()->balance_units);
    }

    public function test_a_wallet_whose_recheck_fails_keeps_the_scan_figures_and_the_audit_goes_on(): void
    {
        $busy = $this->wallet();
        $other = $this->wallet();
        DB::table('wallet_accounts')->where('id', $busy->id)->update(['balance_units' => 7]);
        DB::table('wallet_accounts')->where('id', $other->id)->update(['balance_units' => 9]);

        $failed = 0;
        DB::listen(function ($query) use ($busy, &$failed): void {
            $sql = strtolower($query->sql);
            if (str_contains($sql, 'from "wallet_accounts"') && str_contains($sql, 'limit 1') && $query->bindings === [$busy->id]) {
                $failed++;
                throw new QueryException('sqlite', $query->sql, $query->bindings, new \PDOException('Lock wait timeout exceeded'));
            }
        });

        $mismatches = app(WalletReconciliationService::class)->mismatches();

        $this->assertSame([
            ['walletId' => $busy->id, 'assetType' => 'earnings', 'projected' => 7, 'ledger' => 0],
            ['walletId' => $other->id, 'assetType' => 'earnings', 'projected' => 9, 'ledger' => 0],
        ], $mismatches);
        $this->assertSame(1, $failed);
    }

    private function wallet(): WalletAccount
    {
        $user = User::factory()->create();

        return WalletAccount::query()->create(['user_id' => $user->id, 'asset_type' => 'earnings', 'unit_code' => 'INR_PAISE']);
    }
}
