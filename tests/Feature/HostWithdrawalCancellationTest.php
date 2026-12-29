<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\HostPayoutAccount;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Models\WithdrawalRequest;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\WithdrawalProofFixtures;
use Tests\TestCase;

final class HostWithdrawalCancellationTest extends TestCase
{
    use RefreshDatabase;
    use WithdrawalProofFixtures;

    private const NOT_CANCELLABLE = 'This withdrawal request can no longer be cancelled.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoinRevenueSettingsSeeder::class);
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_host_cancels_own_pending_request_and_gets_the_reservation_back(): void
    {
        [$host, $wallet, $payout] = $this->hostWithFunds(100_000);
        $withdrawal = $this->requestWithdrawal($host, $payout, 'cancel-own-0001');
        $this->assertSame(50_000, $wallet->fresh()->balance_units);
        $this->actingAs($host)->getJson('/api/v1/host/earnings/overview')->assertOk()
            ->assertJsonPath('data.available_balance', '500.00')
            ->assertJsonPath('data.reserved_withdrawals', '500.00');

        $response = $this->postJson('/api/v1/host/withdrawals/'.$withdrawal->id.'/cancel')->assertOk()
            ->assertJsonPath('data.id', $withdrawal->id)
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.can_cancel', false)
            ->assertJsonPath('data.host_message', null)
            ->assertJsonPath('data.rejection_reason', null)
            ->assertJsonPath('toast.title', 'Withdrawal cancelled')
            ->assertJsonPath('toast.message', 'The amount is back in your available balance.');
        $this->assertNotNull($response->json('data.cancelled_at'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $this->assertSame(100_000, $wallet->fresh()->balance_units);
        $releases = WalletLedgerEntry::query()->where('reference_type', 'withdrawal_release')->get();
        $this->assertCount(1, $releases);
        $this->assertSame(50_000, (int) $releases[0]->units);
        $this->assertSame('credit', $releases[0]->direction);
        $this->assertSame(100_000, (int) $releases[0]->balance_after);
        $this->assertSame('withdrawal:'.$withdrawal->request_reference.':release', $releases[0]->idempotency_key);
        $this->assertSame('Withdrawal reservation released after the host cancelled the request.', $releases[0]->reason);
        $this->assertDatabaseHas('withdrawal_status_histories', ['withdrawal_request_id' => $withdrawal->id, 'admin_user_id' => null, 'from_status' => 'pending', 'to_status' => 'cancelled']);
        $this->assertNotNull($withdrawal->fresh()->cancelled_at);

        $this->getJson('/api/v1/host/earnings/overview')->assertOk()
            ->assertJsonPath('data.available_balance', '1000.00')
            ->assertJsonPath('data.reserved_withdrawals', '0.00')
            ->assertJsonPath('data.total_withdrawn', '0.00');
        $this->getJson('/api/v1/host/withdrawals/eligibility')->assertOk()->assertJsonPath('data.withdrawable_balance', '1000.00');
    }

    public function test_cancelling_twice_is_idempotent(): void
    {
        [$host, $wallet, $payout] = $this->hostWithFunds(100_000);
        $withdrawal = $this->requestWithdrawal($host, $payout, 'cancel-twice-001');

        $this->postJson('/api/v1/host/withdrawals/'.$withdrawal->id.'/cancel')->assertOk();
        $this->postJson('/api/v1/host/withdrawals/'.$withdrawal->id.'/cancel')->assertOk()
            ->assertJsonPath('data.id', $withdrawal->id)->assertJsonPath('data.status', 'cancelled');

        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'withdrawal_release')->count());
        $this->assertSame(2, DB::table('withdrawal_status_histories')->where('withdrawal_request_id', $withdrawal->id)->count());
        $this->assertSame(100_000, $wallet->fresh()->balance_units);
    }

    public function test_another_hosts_or_a_missing_request_is_not_found_and_untouched(): void
    {
        [$host, , $payout] = $this->hostWithFunds(100_000);
        $withdrawal = $this->requestWithdrawal($host, $payout, 'cancel-other-001');
        [$other] = $this->hostWithFunds(100_000);

        $this->actingAs($other)->postJson('/api/v1/host/withdrawals/'.$withdrawal->id.'/cancel')->assertNotFound()->assertJsonPath('message', 'Not found.');
        $this->postJson('/api/v1/host/withdrawals/999999/cancel')->assertNotFound()->assertJsonPath('message', 'Not found.');

        $this->assertSame('pending', $withdrawal->fresh()->status);
        $this->assertNull($withdrawal->fresh()->cancelled_at);
        $this->assertSame(0, WalletLedgerEntry::query()->where('reference_type', 'withdrawal_release')->count());
    }

    public function test_approved_and_completed_requests_cannot_be_cancelled(): void
    {
        [$host, , $payout] = $this->hostWithFunds(100_000);
        $approved = $this->requestWithdrawal($host, $payout, 'cancel-approved-1');
        $completed = $this->requestWithdrawal($host, $payout, 'cancel-completed-1');
        $approved->forceFill(['status' => 'approved'])->save();
        $completed->forceFill(['status' => 'completed', 'completed_at' => now()])->save();

        foreach ([$approved, $completed] as $withdrawal) {
            $this->actingAs($host)->postJson('/api/v1/host/withdrawals/'.$withdrawal->id.'/cancel')->assertUnprocessable()
                ->assertJsonPath('errors.withdrawal.0', self::NOT_CANCELLABLE);
            $this->assertNull($withdrawal->fresh()->cancelled_at);
        }
        $this->assertSame(0, WalletLedgerEntry::query()->where('reference_type', 'withdrawal_release')->count());
    }

    public function test_under_review_and_processing_requests_cannot_be_cancelled(): void
    {
        [$host, , $payout] = $this->hostWithFunds(100_000);
        $first = $this->requestWithdrawal($host, $payout, 'cancel-review-0001');
        $second = $this->requestWithdrawal($host, $payout, 'cancel-process-001');
        $first->forceFill(['status' => 'under_review'])->save();
        $second->forceFill(['status' => 'processing'])->save();

        foreach ([$first, $second] as $withdrawal) {
            $this->actingAs($host)->postJson('/api/v1/host/withdrawals/'.$withdrawal->id.'/cancel')->assertUnprocessable()
                ->assertJsonPath('errors.withdrawal.0', self::NOT_CANCELLABLE);
        }
        $this->assertSame(0, WalletLedgerEntry::query()->where('reference_type', 'withdrawal_release')->count());
    }

    public function test_cancel_after_admin_rejection_or_failed_payout_is_refused_and_release_stays_single(): void
    {
        [$host, , $payout] = $this->hostWithFunds(100_000);
        $rejected = $this->requestWithdrawal($host, $payout, 'cancel-rejected-01');
        $failed = $this->requestWithdrawal($host, $payout, 'cancel-failed-0001');
        $this->loginFinanceManager();
        $this->patch('/admin/withdrawals/'.$rejected->id.'/status', ['status' => 'rejected', 'reason' => 'Details do not match.'])->assertRedirect();
        $this->patch('/admin/withdrawals/'.$failed->id.'/status', ['status' => 'approved', 'reason' => 'Looks fine to pay.'])->assertRedirect();
        $this->patch('/admin/withdrawals/'.$failed->id.'/settlement', ['status' => 'failed', 'reason' => 'Bank bounced the transfer.'])->assertRedirect();
        $this->assertSame(2, WalletLedgerEntry::query()->where('reference_type', 'withdrawal_release')->count());
        $this->assertSame('Withdrawal reservation released after a failed payout.', WalletLedgerEntry::query()->where('idempotency_key', 'withdrawal:'.$failed->request_reference.':release')->value('reason'));

        foreach ([$rejected, $failed] as $withdrawal) {
            $this->actingAs($host)->postJson('/api/v1/host/withdrawals/'.$withdrawal->id.'/cancel')->assertUnprocessable()
                ->assertJsonPath('errors.withdrawal.0', self::NOT_CANCELLABLE);
        }
        $this->assertSame(2, WalletLedgerEntry::query()->where('reference_type', 'withdrawal_release')->count());
        $this->assertSame(100_000, WalletAccount::query()->where('user_id', $host->id)->value('balance_units'));
    }

    public function test_admin_cannot_review_a_cancelled_request(): void
    {
        [$host, , $payout] = $this->hostWithFunds(100_000);
        $withdrawal = $this->requestWithdrawal($host, $payout, 'cancel-admin-0001');
        $this->actingAs($host)->postJson('/api/v1/host/withdrawals/'.$withdrawal->id.'/cancel')->assertOk();
        $this->loginFinanceManager();

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => 'approved', 'reason' => 'Approve anyway.'])->assertSessionHasErrors('status');
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => 'rejected', 'reason' => 'Reject anyway.'])->assertSessionHasErrors('status');
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', ['status' => 'completed', 'payment_proof_id' => $this->paymentProof($withdrawal)->id, 'settlement_reference' => 'UTR000111222', 'reason' => 'Pay anyway.'])->assertSessionHasErrors('status');
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', ['status' => 'failed', 'reason' => 'Fail anyway.'])->assertSessionHasErrors('status');

        $this->assertSame('cancelled', $withdrawal->fresh()->status);
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'withdrawal_release')->count());
    }

    public function test_rejected_request_shows_only_the_host_message_never_the_internal_reason(): void
    {
        [$host, , $payout] = $this->hostWithFunds(100_000);
        $withdrawal = $this->requestWithdrawal($host, $payout, 'msg-rejected-0001');
        $this->loginFinanceManager();
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', [
            'status' => 'rejected', 'reason' => 'INTERNAL fraud score 92', 'host_message' => 'Bank name did not match your account.',
        ])->assertRedirect();

        $response = $this->actingAs($host)->getJson('/api/v1/host/withdrawals')->assertOk();
        $row = $response->json('data.data.0');
        $this->assertSame('rejected', $row['status']);
        $this->assertSame('Bank name did not match your account.', $row['host_message']);
        $this->assertSame($row['host_message'], $row['rejection_reason']);
        $this->assertFalse($row['can_cancel']);
        $this->assertStringNotContainsString('INTERNAL', $response->getContent());
        $this->assertStringNotContainsString('fraud', $response->getContent());
    }

    public function test_rejection_without_a_host_message_gives_null_fields(): void
    {
        [$host, , $payout] = $this->hostWithFunds(100_000);
        $withdrawal = $this->requestWithdrawal($host, $payout, 'msg-none-00000001');
        $this->loginFinanceManager();
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => 'rejected', 'reason' => 'INTERNAL fraud score 92'])->assertRedirect();

        $response = $this->actingAs($host)->getJson('/api/v1/host/withdrawals')->assertOk()
            ->assertJsonPath('data.data.0.host_message', null)
            ->assertJsonPath('data.data.0.rejection_reason', null);
        $this->assertStringNotContainsString('INTERNAL', $response->getContent());
    }

    public function test_failed_payout_exposes_the_host_message_but_not_the_internal_reason(): void
    {
        [$host, , $payout] = $this->hostWithFunds(100_000);
        $withdrawal = $this->requestWithdrawal($host, $payout, 'msg-failed-000001');
        $this->loginFinanceManager();
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => 'approved', 'reason' => 'Approved.'])->assertRedirect();
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', [
            'status' => 'failed', 'reason' => 'INTERNAL bank ops ticket 77', 'host_message' => 'The bank could not accept the transfer.',
        ])->assertRedirect();

        $response = $this->actingAs($host)->getJson('/api/v1/host/withdrawals')->assertOk()
            ->assertJsonPath('data.data.0.status', 'failed')
            ->assertJsonPath('data.data.0.host_message', 'The bank could not accept the transfer.')
            ->assertJsonPath('data.data.0.rejection_reason', null);
        $this->assertStringNotContainsString('INTERNAL', $response->getContent());
    }

    public function test_host_message_is_hidden_unless_rejected_or_failed(): void
    {
        [$host, , $payout] = $this->hostWithFunds(100_000);
        $approved = $this->requestWithdrawal($host, $payout, 'msg-hidden-000001');
        $completed = $this->requestWithdrawal($host, $payout, 'msg-hidden-000002');
        $approved->forceFill(['status' => 'approved', 'host_message' => 'Secret note'])->save();
        $completed->forceFill(['status' => 'completed', 'host_message' => 'Secret note', 'review_reason' => 'INTERNAL'])->save();

        $response = $this->actingAs($host)->getJson('/api/v1/host/withdrawals')->assertOk();
        foreach ($response->json('data.data') as $row) {
            $this->assertNull($row['host_message']);
            $this->assertNull($row['rejection_reason']);
        }
        $this->assertStringNotContainsString('Secret note', $response->getContent());
    }

    public function test_resource_shape_and_can_cancel_flag(): void
    {
        [$host, , $payout] = $this->hostWithFunds(100_000);
        $withdrawal = $this->requestWithdrawal($host, $payout, 'shape-000000001');

        $this->actingAs($host)->getJson('/api/v1/host/withdrawals')->assertOk()
            ->assertJsonPath('data.data.0.can_cancel', true)
            ->assertJsonStructure(['data' => ['data' => ['*' => [
                'id', 'reference', 'amount', 'currency', 'status', 'requested_at', 'processed_at', 'completed_at', 'cancelled_at',
                'settlement_reference', 'payout_method' => ['bank_name', 'masked_account_number'], 'host_message', 'rejection_reason', 'can_cancel',
            ]]]]);
        $this->postJson('/api/v1/host/withdrawals/'.$withdrawal->id.'/cancel')->assertOk()
            ->assertJsonStructure(['data' => ['id', 'reference', 'amount', 'status', 'cancelled_at', 'host_message', 'rejection_reason', 'can_cancel'], 'toast']);
    }

    public function test_summary_figures_stay_consistent_through_pay_and_cancel(): void
    {
        [$host, , $payout] = $this->hostWithFunds(150_000);
        $paid = $this->requestWithdrawal($host, $payout, 'summary-00000001');
        $this->loginFinanceManager();
        $this->patch('/admin/withdrawals/'.$paid->id.'/status', ['status' => 'approved', 'reason' => 'Approved.'])->assertRedirect();
        $this->patch('/admin/withdrawals/'.$paid->id.'/settlement', ['status' => 'completed', 'payment_proof_id' => $this->paymentProof($paid)->id, 'settlement_reference' => 'UTR555666777', 'reason' => 'Paid.'])->assertRedirect();
        $open = $this->requestWithdrawal($host, $payout, 'summary-00000002');

        $this->actingAs($host)->getJson('/api/v1/host/earnings/overview')->assertOk()
            ->assertJsonPath('data.reserved_withdrawals', '500.00')
            ->assertJsonPath('data.total_withdrawn', '500.00')
            ->assertJsonPath('data.available_balance', '500.00');

        $this->postJson('/api/v1/host/withdrawals/'.$open->id.'/cancel')->assertOk();
        $this->getJson('/api/v1/host/earnings/overview')->assertOk()
            ->assertJsonPath('data.reserved_withdrawals', '0.00')
            ->assertJsonPath('data.total_withdrawn', '500.00')
            ->assertJsonPath('data.available_balance', '1000.00');
    }

    public function test_legacy_unreserved_pending_request_cancels_without_a_release_entry(): void
    {
        [$host, $wallet] = $this->hostWithFunds(100_000);
        $id = DB::table('withdrawal_requests')->insertGetId([
            'request_reference' => (string) Str::uuid(), 'user_id' => $host->id, 'amount_minor' => 40_000, 'currency' => 'INR',
            'status' => 'pending', 'requested_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($host)->getJson('/api/v1/host/earnings/overview')->assertJsonPath('data.available_balance', '600.00');

        $this->postJson('/api/v1/host/withdrawals/'.$id.'/cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->assertSame(0, WalletLedgerEntry::query()->where('reference_type', 'withdrawal_release')->count());
        $this->assertSame(100_000, $wallet->fresh()->balance_units);
        $this->getJson('/api/v1/host/earnings/overview')->assertJsonPath('data.available_balance', '1000.00');
    }

    public function test_guests_and_non_hosts_cannot_cancel(): void
    {
        [$host, , $payout] = $this->hostWithFunds(100_000);
        $withdrawal = $this->requestWithdrawal($host, $payout, 'auth-00000000001');
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/v1/host/withdrawals/'.$withdrawal->id.'/cancel')->assertUnauthorized();

        $customer = User::factory()->create();
        $customer->profile()->create(['account_type' => 'boy']);
        $this->actingAs($customer)->postJson('/api/v1/host/withdrawals/'.$withdrawal->id.'/cancel')->assertForbidden();

        $unverified = User::factory()->acceptedHostTerms()->create();
        $unverified->forceFill(['is_paid_host' => true, 'is_verified' => false])->save();
        $unverified->profile()->create(['account_type' => 'girl']);
        $this->actingAs($unverified)->postJson('/api/v1/host/withdrawals/'.$withdrawal->id.'/cancel')->assertForbidden();
        $this->assertSame('pending', $withdrawal->fresh()->status);
    }

    public function test_a_verified_host_locked_on_the_terms_can_still_cancel(): void
    {
        [$host, , $payout] = $this->hostWithFunds(100_000);
        $withdrawal = $this->requestWithdrawal($host, $payout, 'locked-000000001');
        DB::table('user_agreement_acceptances')->where('user_id', $host->id)->delete();

        $this->actingAs($host)->postJson('/api/v1/host/withdrawals/'.$withdrawal->id.'/cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->getJson('/api/v1/home')->assertForbidden()->assertJsonPath('code', 'host_terms_required');
    }

    public function test_mobile_twin_cancels_too(): void
    {
        [$host, , $payout] = $this->hostWithFunds(100_000);
        $withdrawal = $this->requestWithdrawal($host, $payout, 'mobile-00000001');

        $this->actingAs($host)->postJson('/api/mobile/v1/host/withdrawals/'.$withdrawal->id.'/cancel')->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
    }

    public function test_the_route_is_throttled(): void
    {
        $middleware = Route::getRoutes()->getByName('api.host.withdrawals.cancel')->gatherMiddleware();

        $this->assertContains('throttle:10,1,host-withdrawal-cancel', $middleware);
    }

    /** @return array{0: User, 1: WalletAccount, 2: HostPayoutAccount} */
    private function hostWithFunds(int $paise): array
    {
        $host = User::factory()->acceptedHostTerms()->create();
        $host->forceFill(['is_paid_host' => true, 'is_verified' => true])->save();
        $host->profile()->create(['account_type' => 'girl']);
        $walletId = DB::table('wallet_accounts')->insertGetId([
            'user_id' => $host->id, 'asset_type' => 'earnings', 'unit_code' => 'INR_PAISE',
            'balance_units' => $paise, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $payout = HostPayoutAccount::query()->forceCreate([
            'user_id' => $host->id, 'account_holder_name' => 'Verified Host', 'bank_name' => 'Example Bank',
            'account_number' => '123456789012', 'account_number_last4' => '9012', 'ifsc_code' => 'ABCD0123456',
            'verification_status' => 'verified', 'verified_at' => now(),
        ]);

        return [$host->fresh(), WalletAccount::query()->findOrFail($walletId), $payout];
    }

    private function requestWithdrawal(User $host, HostPayoutAccount $payout, string $key, string $amount = '500.00'): WithdrawalRequest
    {
        $id = $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => $amount, 'payout_account_id' => $payout->id, 'idempotency_key' => 'host-withdrawal:'.$key])
            ->assertCreated()->json('data.id');

        return WithdrawalRequest::query()->findOrFail($id);
    }

    private function loginFinanceManager(): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Finance Manager', 'email' => 'cancel-manager@example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'finance-manager')->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
