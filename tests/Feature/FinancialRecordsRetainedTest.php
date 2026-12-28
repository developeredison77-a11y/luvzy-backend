<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\HostPayoutAccount;
use App\Models\WithdrawalPayoutDetails;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\DeletionFixtures;
use Tests\TestCase;

final class FinancialRecordsRetainedTest extends TestCase
{
    use DeletionFixtures, RefreshDatabase;

    public function test_ledger_purchases_and_withdrawals_are_untouched_and_balances_do_not_change(): void
    {
        $boy = $this->member();
        $girl = $this->member('girl');
        $wallet = app(MemberWalletService::class)->coinWallet($boy);
        DB::table('wallet_accounts')->where('id', $wallet->id)->update(['balance_units' => 250]);
        DB::table('wallet_ledger_entries')->insert(['wallet_account_id' => $wallet->id, 'direction' => 'credit', 'units' => 250, 'balance_after' => 250, 'idempotency_key' => 'synthetic-1', 'reason' => 'Synthetic', 'created_at' => now()]);
        $withdrawalId = $this->withdrawal($girl, 'completed');
        WithdrawalPayoutDetails::query()->create(['withdrawal_request_id' => $withdrawalId, 'account_holder_name' => 'Holder Name', 'bank_name' => 'Bank Name', 'account_number' => '123456789012', 'ifsc_code' => 'TEST0000001']);
        $account = HostPayoutAccount::query()->create(['user_id' => $girl->id, 'account_holder_name' => 'Holder Name', 'bank_name' => 'Bank Name', 'account_number' => '123456789012', 'account_number_last4' => '9012', 'ifsc_code' => 'TEST0000001']);
        DB::table('host_payout_accounts')->where('id', $account->id)->update(['verification_status' => 'verified', 'account_fingerprint' => str_repeat('f', 64)]);

        $snapshot = fn (): array => [
            DB::table('wallet_accounts')->orderBy('id')->get()->toArray(),
            DB::table('wallet_ledger_entries')->orderBy('id')->get()->toArray(),
            DB::table('coin_purchases')->get()->toArray(),
            DB::table('withdrawal_requests')->get()->toArray(),
        ];
        $before = $snapshot();

        $this->deleteAccount($boy);
        $this->deleteAccount($girl);

        $this->assertEquals($before, $snapshot());
        $details = WithdrawalPayoutDetails::query()->sole();
        $this->assertSame(['erased', 'erased', 'erased', 'erased'], [$details->account_holder_name, $details->bank_name, $details->account_number, $details->ifsc_code]);
        $account->refresh();
        $this->assertSame('erased', $account->account_number);
        $this->assertSame('9012', $account->account_number_last4);
        $this->assertSame('verified', $account->verification_status);
        $this->assertNull($account->getAttribute('account_fingerprint'));
    }
}
