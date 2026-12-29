<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\HostPayoutAccount;
use App\Models\PaymentAlert;
use App\Models\User;
use App\Models\UserRiskSignal;
use App\Models\WithdrawalRequest;
use App\Services\Admin\WithdrawalRiskPresenter;
use App\Services\Wallet\EarningsHoldService;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Referrals\Concerns\ReferralHoldFixtures;
use Tests\TestCase;

/** Withdrawal approval protections: funding-risk acknowledgement, insider separation of duties, fail-closed approval, payout snapshot mismatch. */
final class AdminWithdrawalFraudProtectionsTest extends TestCase
{
    use ReferralHoldFixtures;
    use RefreshDatabase;

    private const REASON = 'Eligibility reviewed against current approved evidence.';

    private HostPayoutAccount $payout;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->seed(CoinRevenueSettingsSeeder::class);
        $this->setUpReferrals();
    }

    /** @return array{0: User, 1: WithdrawalRequest} a verified host with Rs 1000 and a pending Rs 500 request (with its payout snapshot) */
    private function hostWithRequest(): array
    {
        $host = User::factory()->acceptedHostTerms()->create();
        $host->forceFill(['is_paid_host' => true, 'is_verified' => true, 'status' => 'active'])->save();
        $host->profile()->create(['account_type' => 'girl']);
        DB::table('wallet_accounts')->insert(['user_id' => $host->id, 'asset_type' => 'earnings', 'unit_code' => 'INR_PAISE', 'balance_units' => 100_000, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->payout = HostPayoutAccount::query()->forceCreate([
            'user_id' => $host->id, 'account_holder_name' => 'Verified Host', 'bank_name' => 'Example Bank', 'account_number' => '123456789012',
            'account_number_last4' => '9012', 'ifsc_code' => 'ABCD0123456', 'verification_status' => 'verified', 'verified_at' => now(),
        ]);
        $host = $host->fresh();
        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => '500.00', 'payout_account_id' => $this->payout->id, 'idempotency_key' => 'fraud-test-000001'])->assertCreated();

        return [$host, WithdrawalRequest::query()->where('user_id', $host->id)->firstOrFail()];
    }

    /** A payer whose account is old, so only the scenario under test raises flags. */
    private function oldBoy(string $name = 'Payer'): User
    {
        $boy = $this->boy($name);
        DB::table('users')->where('id', $boy->id)->update(['created_at' => now()->subDays(60)]);

        return $boy->fresh();
    }

    private function pay(User $payer, User $host, int $paise, ?\DateTimeInterface $at = null): void
    {
        $call = $this->callSession($payer, $host);
        $this->ledgerEntry($host, 'earnings', 'credit', $paise, 'call_gift_earning', (string) $call->id, $at === null ? null : Carbon::instance($at));
    }

    private function alert(User $user, string $rule = 'pair_coins_24h', string $status = PaymentAlert::OPEN): void
    {
        PaymentAlert::query()->create(['user_id' => $user->id, 'rule' => $rule, 'count' => 5, 'window_minutes' => 60, 'status' => $status, 'first_seen_at' => now(), 'last_seen_at' => now()]);
    }

    private function approve(WithdrawalRequest $withdrawal, array $extra = [], bool $json = false)
    {
        $body = ['status' => 'approved', 'reason' => self::REASON] + $extra;
        $url = '/admin/withdrawals/'.$withdrawal->id.'/status';

        return $json ? $this->patchJson($url, $body) : $this->patch($url, $body);
    }

    private function makeAdmin(string $email): AdminUser
    {
        $admin = AdminUser::query()->create(['name' => 'Approver '.$email, 'email' => $email, 'password' => Hash::make('correct-horse-battery-staple')]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'finance-manager')->value('id'));

        return $admin;
    }

    private function signIn(AdminUser $admin): AdminUser
    {
        $this->post('/admin/logout');
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple'])->assertRedirect();

        return $admin;
    }

    // ---- F1 ----

    public function test_f1_a_payer_with_an_open_alert_is_flagged_and_approval_needs_the_acknowledgement(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $payer = $this->oldBoy();
        $this->pay($payer, $host, 20_000);
        $this->alert($payer);
        $admin = $this->loginAs('finance-manager');

        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('riskPanel.payers.0.userId', $payer->id)->where('riskPanel.payers.0.openAlerts', ['pair_coins_24h'])
            ->where('riskPanel.payers.0.flags', ['payer_open_alert'])
            ->where('riskPanel.flags.0.code', 'payer_open_alert')->where('riskPanel.flags.0.payerUserId', $payer->id));

        $this->approve($withdrawal, [], true)->assertStatus(422)->assertJsonValidationErrors('acknowledge_funding_risk');
        $this->assertSame('pending', $withdrawal->fresh()->status);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'withdrawals.approved')->count());

        // Round 3 (B3): the acknowledgement carries the hash of the warnings the page showed.
        $seen = app(WithdrawalRiskPresenter::class)->panel($host->id)['flagsHash'];
        $this->approve($withdrawal, ['acknowledge_funding_risk' => true, 'seen_funding_flags' => $seen])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('approved', $withdrawal->fresh()->status);
        $after = AdminAuditLog::query()->where('action', 'withdrawals.approved')->sole()->after_values;
        $this->assertTrue($after['funding_risk_acknowledged']);
        $this->assertSame([['code' => 'payer_open_alert', 'payer_user_id' => $payer->id]], $after['funding_risk_flags']);
        $this->assertSame($admin->id, AdminAuditLog::query()->where('action', 'withdrawals.approved')->sole()->admin_user_id);
    }

    public function test_f1_a_clean_host_needs_no_acknowledgement(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $this->pay($this->oldBoy(), $host, 20_000);
        $this->loginAs('finance-manager');

        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertInertia(fn (Assert $page) => $page
            ->where('riskPanel.flags', [])->where('riskPanel.payers.0.flags', [])->where('riskPanel.payers.0.accountAgeDays', 60));
        $this->approve($withdrawal)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('approved', $withdrawal->fresh()->status);
        $after = AdminAuditLog::query()->where('action', 'withdrawals.approved')->sole()->after_values;
        $this->assertArrayNotHasKey('funding_risk_flags', $after);
    }

    public function test_f1_an_open_alert_on_the_host_is_a_flag(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $this->pay($this->oldBoy(), $host, 20_000);
        $this->alert($host, 'host_single_payer_share_7d');
        $this->loginAs('finance-manager');

        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertInertia(fn (Assert $page) => $page
            ->where('riskPanel.host.openAlerts', ['host_single_payer_share_7d'])->where('riskPanel.flags.0.code', 'host_open_alert')->where('riskPanel.flags.0.payerUserId', null));
        $this->approve($withdrawal, [], true)->assertStatus(422)->assertJsonValidationErrors('acknowledge_funding_risk');
    }

    public function test_f1_a_resolved_alert_does_not_flag(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $payer = $this->oldBoy();
        $this->pay($payer, $host, 20_000);
        $this->alert($payer, 'pair_coins_24h', PaymentAlert::RESOLVED);
        $this->loginAs('finance-manager');

        $this->approve($withdrawal)->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_f1_a_new_payer_account_with_a_fresh_purchase_and_a_dispute_history_shows_ages_and_counts(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $payer = $this->boy('Fresh Payer');
        $this->purchase($payer, ['paid_at' => now()->subHours(5)]);
        $this->purchase($payer, ['paid_at' => now()->subDays(20), 'refunded_minor' => 500, 'status' => 'partially_refunded']);
        $this->purchase($payer, ['paid_at' => now()->subDays(30), 'dispute_status' => 'lost']);
        $this->pay($payer, $host, 20_000);
        $this->loginAs('finance-manager');

        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertInertia(fn (Assert $page) => $page
            ->where('riskPanel.payers.0.accountAgeDays', 0)->where('riskPanel.payers.0.youngestPurchaseAgeDays', 0)
            ->where('riskPanel.payers.0.refundCount', 1)->where('riskPanel.payers.0.disputeCount', 1)
            ->where('riskPanel.payers.0.flags', ['payer_new_account', 'payer_recent_purchase', 'payer_refund_history']));
        $this->approve($withdrawal, [], true)->assertStatus(422)->assertJsonValidationErrors('acknowledge_funding_risk');
    }

    public function test_f1_a_payer_sharing_a_signal_with_the_host_is_flagged_by_kind_only(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $payer = $this->oldBoy();
        $this->pay($payer, $host, 20_000);
        foreach ([$host, $payer] as $user) {
            (new UserRiskSignal)->forceFill(['user_id' => $user->id, 'kind' => 'device', 'value_hmac' => str_repeat('ab', 32), 'first_seen_at' => now(), 'last_seen_at' => now()])->save();
        }
        $this->loginAs('finance-manager');

        $response = $this->get('/admin/withdrawals/'.$withdrawal->id)->assertInertia(fn (Assert $page) => $page
            ->where('riskPanel.payers.0.sharedSignalKinds', ['device'])->where('riskPanel.payers.0.flags', ['payer_linked_to_host']));
        $this->assertStringNotContainsString(str_repeat('ab', 32), (string) $response->getContent());
        $this->approve($withdrawal, [], true)->assertStatus(422);
    }

    public function test_f1_referral_reward_coins_spent_on_this_host_are_shown_and_flagged(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        [$referral] = $this->rewardedReferrer(0);
        $referrer = $referral->referrer;
        DB::table('users')->where('id', $referrer->id)->update(['created_at' => now()->subDays(60)]);
        $this->gift($referrer, $host, 11, 1, 200);
        DB::table('call_sessions')->insert([
            'id' => 11, 'caller_id' => $referrer->id, 'callee_id' => $host->id, 'type' => 'video', 'mode' => 'direct', 'status' => 'ended', 'channel_name' => 'lvz_ref_11',
            'idempotency_key' => 'call-ref-11', 'rate_coins_per_minute' => 40, 'is_billable' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->loginAs('finance-manager');

        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertInertia(fn (Assert $page) => $page
            ->where('riskPanel.payers.0.userId', $referrer->id)->where('riskPanel.payers.0.referralRewardCoinsOnHost', 200)
            ->where('riskPanel.payers.0.flags', fn ($flags) => in_array('payer_referral_reward_coins', collect($flags)->all(), true)));
    }

    public function test_f1_the_panel_covers_the_earnings_still_in_the_balance_not_only_those_since_the_last_payout(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $old = $this->oldBoy('Old Payer');
        $new = $this->oldBoy('New Payer');
        $this->pay($old, $host, 50_000, now()->subDays(10));
        $this->pay($new, $host, 8_000);
        WithdrawalRequest::query()->forceCreate([
            'request_reference' => 'prior-paid', 'user_id' => $host->id, 'amount_minor' => 50_000, 'currency' => 'INR', 'status' => 'completed',
            'idempotency_key' => 'prior-paid-key-1', 'completed_at' => now()->subDays(3),
        ]);
        $this->loginAs('finance-manager');

        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertInertia(fn (Assert $page) => $page
            // Round 3 (B1a): the window follows the balance (here Rs 500 left plus the Rs 500 request), not the last payout.
            ->where('riskPanel.sinceLastPayout', false)->where('riskPanel.totalPaise', 58_000)->has('riskPanel.payers', 2)->where('riskPanel.payers.0.userId', $old->id));
    }

    public function test_f1_a_shared_payout_account_is_flagged_when_the_fingerprint_service_reports_hosts(): void
    {
        $class = 'App\\Services\\Fraud\\PayoutAccountFingerprintService';
        if (! class_exists($class)) {
            $this->markTestSkipped('PayoutAccountFingerprintService is delivered by the F3 change.');
        }
        [$host, $withdrawal] = $this->hostWithRequest();
        $other = $this->girl('Other Host');
        $this->app->instance($class, new class($other->id)
        {
            public function __construct(private readonly int $other) {}

            /** @return list<int> */
            public function sharedHostIds(int $hostId): array
            {
                return [$this->other];
            }
        });
        $this->loginAs('finance-manager');

        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertInertia(fn (Assert $page) => $page
            ->where('riskPanel.host.sharedPayoutHostIds', [$other->id])->where('riskPanel.flags.0.code', 'host_shared_payout_account'));
    }

    public function test_f1_a_reversal_after_a_payout_records_a_realized_loss_alert_once_and_still_holds(): void
    {
        $host = $this->girl('Paid Host');
        $payer = $this->oldBoy();
        $purchase = $this->purchase($payer, ['paid_at' => now()->subDays(2)]);
        $this->callSession($payer, $host, ['created_at' => now()->subDay()]);
        WithdrawalRequest::query()->forceCreate([
            'request_reference' => 'paid-after', 'user_id' => $host->id, 'amount_minor' => 30_000, 'currency' => 'INR', 'status' => 'completed',
            'idempotency_key' => 'paid-after-key-01', 'completed_at' => now()->subHours(3), 'net_payable_minor' => 28_500,
        ]);
        // A row from before the fee has no net amount: the gross counts.
        WithdrawalRequest::query()->forceCreate([
            'request_reference' => 'paid-after-legacy', 'user_id' => $host->id, 'amount_minor' => 1_000, 'currency' => 'INR', 'status' => 'completed',
            'idempotency_key' => 'paid-after-key-02', 'completed_at' => now()->subHours(2),
        ]);
        // Paid out before the purchase: not a realized loss for it.
        $before = $this->girl('Earlier Host');
        $this->callSession($payer, $before, ['created_at' => now()->subDay()]);
        WithdrawalRequest::query()->forceCreate([
            'request_reference' => 'paid-before', 'user_id' => $before->id, 'amount_minor' => 9_000, 'currency' => 'INR', 'status' => 'completed',
            'idempotency_key' => 'paid-before-key-1', 'completed_at' => now()->subDays(5),
        ]);
        $service = app(EarningsHoldService::class);

        $held = $service->holdHostsPaidBy($purchase, 'Refunded after being spent.');
        $service->holdHostsPaidBy($purchase, 'Refunded after being spent.');

        $this->assertEqualsCanonicalizing([$host->id, $before->id], $held);
        $this->assertNotNull($host->fresh()->earnings_held_at);
        $alert = PaymentAlert::query()->where('rule', 'reversal_after_payout')->sole();
        $this->assertSame($host->id, (int) $alert->user_id);
        $this->assertSame($purchase->id, (int) $alert->coin_purchase_id);
        $this->assertSame(29_500, (int) $alert->count);
        $this->assertSame(PaymentAlert::OPEN, $alert->status);
    }

    public function test_f1_a_host_with_no_payout_since_the_purchase_gets_no_loss_alert(): void
    {
        $host = $this->girl('Unpaid Host');
        $payer = $this->oldBoy();
        $purchase = $this->purchase($payer, ['paid_at' => now()->subDays(2)]);
        $this->callSession($payer, $host, ['created_at' => now()->subDay()]);

        app(EarningsHoldService::class)->holdHostsPaidBy($purchase, 'Refunded after being spent.');

        $this->assertNotNull($host->fresh()->earnings_held_at);
        $this->assertSame(0, PaymentAlert::query()->where('rule', 'reversal_after_payout')->count());
    }

    // ---- F4 ----

    /** The boy got coins from the admin by hand, then paid the host. */
    private function creditBoyAsAdmin(User $boy, int $adminId): void
    {
        $entry = $this->ledgerEntry($boy, 'coins', 'credit', 500, 'admin_adjustment', 'manual', now()->subDays(2));
        DB::table('wallet_ledger_entries')->where('id', $entry->id)->update(['admin_user_id' => $adminId]);
    }

    public function test_f4_the_admin_who_credited_a_payer_cannot_approve_but_another_admin_can(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $boy = $this->oldBoy();
        $a = $this->signIn($this->makeAdmin('admin-a@fraud.example.test'));
        $b = $this->makeAdmin('admin-b@fraud.example.test');
        $this->creditBoyAsAdmin($boy, $a->id);
        $this->pay($boy, $host, 20_000);

        $this->approve($withdrawal, [], true)->assertStatus(422)->assertJsonValidationErrors('status');
        $this->assertStringContainsString('another administrator must approve', (string) collect($this->approve($withdrawal, [], true)->json('errors.status'))->first());
        $this->assertSame('pending', $withdrawal->fresh()->status);

        $this->signIn($b);
        $this->approve($withdrawal)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('approved', $withdrawal->fresh()->status);
        $this->assertSame($b->id, AdminAuditLog::query()->where('action', 'withdrawals.approved')->sole()->admin_user_id);
    }

    public function test_f4_a_credit_made_after_the_last_payment_or_to_a_stranger_does_not_block(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $boy = $this->oldBoy();
        $stranger = $this->oldBoy('Stranger');
        $a = $this->signIn($this->makeAdmin('admin-a@fraud.example.test'));
        $this->makeAdmin('admin-b@fraud.example.test');
        $this->pay($boy, $host, 20_000, now()->subDays(5));
        $entry = $this->ledgerEntry($boy, 'coins', 'credit', 500, 'admin_adjustment', 'manual', now()->subDay()); // after the boy's last payment
        DB::table('wallet_ledger_entries')->where('id', $entry->id)->update(['admin_user_id' => $a->id]);
        $this->creditBoyAsAdmin($stranger, $a->id); // never paid this host

        $this->approve($withdrawal)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('approved', $withdrawal->fresh()->status);
    }

    public function test_f4_the_only_active_approver_passes_and_the_exception_is_audited(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $boy = $this->oldBoy();
        $a = $this->signIn($this->makeAdmin('admin-a@fraud.example.test'));
        $this->creditBoyAsAdmin($boy, $a->id);
        $this->pay($boy, $host, 20_000);

        $this->approve($withdrawal)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('approved', $withdrawal->fresh()->status);
        $after = AdminAuditLog::query()->where('action', 'withdrawals.approved')->sole()->after_values;
        $this->assertSame(['admin_coin_credit_to_payer'], $after['separation_of_duties_exceptions']);
    }

    public function test_f4_the_admin_who_released_the_hosts_hold_recently_cannot_approve(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $a = $this->signIn($this->makeAdmin('admin-a@fraud.example.test'));
        $b = $this->makeAdmin('admin-b@fraud.example.test');
        $host->forceFill(['earnings_held_at' => now(), 'earnings_hold_reason' => 'Chargeback'])->save();
        $this->patch('/admin/users/'.$host->id.'/earnings-hold', ['earnings_held' => false, 'reason' => 'Payment reviewed with the bank.'])->assertRedirect();
        $this->assertNull($host->fresh()->earnings_held_at);

        $this->approve($withdrawal, [], true)->assertStatus(422);
        $this->assertStringContainsString('released this host', (string) collect($this->approve($withdrawal, [], true)->json('errors.status'))->first());

        $this->signIn($b);
        $this->approve($withdrawal)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('approved', $withdrawal->fresh()->status);
    }

    public function test_f4_a_release_older_than_30_days_does_not_block(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $a = $this->signIn($this->makeAdmin('admin-a@fraud.example.test'));
        $this->makeAdmin('admin-b@fraud.example.test');
        $log = AdminAuditLog::query()->create(['admin_user_id' => $a->id, 'action' => 'users.earnings_hold_released', 'subject_type' => User::class, 'subject_id' => (string) $host->id, 'result' => 'succeeded']);
        DB::table('admin_audit_logs')->where('id', $log->id)->update(['created_at' => now()->subDays(31)]);

        $this->approve($withdrawal)->assertRedirect()->assertSessionHasNoErrors();
    }

    // ---- F8 ----

    public function test_f8_approval_is_refused_without_a_payout_account_or_a_host(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $this->loginAs('finance-manager');

        DB::table('withdrawal_requests')->where('id', $withdrawal->id)->update(['payout_account_id' => null]);
        $this->approve($withdrawal, [], true)->assertStatus(422)->assertJsonValidationErrors('status');
        $this->assertStringContainsString('no payout account', (string) collect($this->approve($withdrawal, [], true)->json('errors.status'))->first());

        DB::table('withdrawal_requests')->where('id', $withdrawal->id)->update(['payout_account_id' => $this->payout->id, 'user_id' => null]);
        $this->approve($withdrawal, [], true)->assertStatus(422)->assertJsonValidationErrors('status');
        $this->assertStringContainsString('no longer exists', (string) collect($this->approve($withdrawal, [], true)->json('errors.status'))->first());

        $this->assertSame('pending', $withdrawal->fresh()->status);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'withdrawals.approved')->count());
        // Rejecting stays possible.
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => 'rejected', 'reason' => 'No payout account or host.'])->assertRedirect();
        $this->assertSame('rejected', $withdrawal->fresh()->status);
        $this->assertNotNull($host);
    }

    // ---- F9 ----

    private function changeBankAccount(string $number = '999988887777', string $ifsc = 'ABCD0123456'): void
    {
        $this->payout->forceFill(['account_number' => $number, 'account_number_last4' => substr($number, -4), 'ifsc_code' => $ifsc])->save();
        // A details change resets verification; the administrator verified the new account.
        $this->payout->forceFill(['verification_status' => 'verified', 'verified_at' => now()])->save();
    }

    public function test_f9_a_matching_snapshot_shows_no_banner_and_needs_no_confirmation(): void
    {
        [, $withdrawal] = $this->hostWithRequest();
        $this->loginAs('finance-manager');

        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertInertia(fn (Assert $page) => $page->where('payoutMismatch', null));
        $this->approve($withdrawal)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('payout_mismatch_acknowledged', AdminAuditLog::query()->where('action', 'withdrawals.approved')->sole()->after_values);
    }

    public function test_f9_a_changed_payout_account_shows_the_banner_and_needs_the_confirmation(): void
    {
        [, $withdrawal] = $this->hostWithRequest();
        $this->changeBankAccount();
        $this->loginAs('finance-manager');

        $response = $this->get('/admin/withdrawals/'.$withdrawal->id)->assertInertia(fn (Assert $page) => $page
            ->where('payoutMismatch.fields', ['account_number'])->where('payoutMismatch.snapshotLast4', '9012')->where('payoutMismatch.currentLast4', '7777')
            ->where('payoutMismatch.snapshotIfsc', 'ABCD0123456'));
        $this->assertStringNotContainsString('123456789012', (string) $response->getContent());
        $this->assertStringNotContainsString('999988887777', (string) $response->getContent());

        $this->approve($withdrawal, [], true)->assertStatus(422)->assertJsonValidationErrors('acknowledge_payout_mismatch');
        $this->assertSame('pending', $withdrawal->fresh()->status);

        $this->approve($withdrawal, ['acknowledge_payout_mismatch' => true])->assertRedirect()->assertSessionHasNoErrors();
        $after = AdminAuditLog::query()->where('action', 'withdrawals.approved')->sole()->after_values;
        $this->assertTrue($after['payout_mismatch_acknowledged']);
        $this->assertSame(['account_number'], $after['payout_mismatch_fields']);
    }

    public function test_f9_a_changed_ifsc_alone_is_a_mismatch(): void
    {
        [, $withdrawal] = $this->hostWithRequest();
        $this->changeBankAccount('123456789012', 'WXYZ0654321');
        $this->loginAs('finance-manager');

        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertInertia(fn (Assert $page) => $page->where('payoutMismatch.fields', ['ifsc']));
        $this->approve($withdrawal, [], true)->assertStatus(422)->assertJsonValidationErrors('acknowledge_payout_mismatch');
    }

    // ---- F10 ----

    public function test_f10_open_payer_disputes_show_in_the_release_form_props_and_the_release_audit(): void
    {
        $host = $this->girl('Held Host');
        $payer = $this->oldBoy();
        $this->pay($payer, $host, 20_000);
        $disputed = $this->purchase($payer, ['dispute_status' => 'open', 'disputed_at' => now()->subDay(), 'amount_minor' => 5000]);
        $this->purchase($payer, ['dispute_status' => 'won']);
        $host->forceFill(['earnings_held_at' => now(), 'earnings_hold_reason' => 'Chargeback'])->save();
        $this->loginAs('super-admin');

        $this->get('/admin/users/'.$host->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('details.account.earningsHoldDisputes', 1)->where('details.account.earningsHoldDisputes.0.purchaseId', $disputed->id)
            ->where('details.account.earningsHoldDisputes.0.payerUserId', $payer->id)->where('details.account.earningsHoldDisputes.0.amountMinor', 5000)
            ->where('details.account.earningsHoldDisputes.0.status', 'open'));

        $this->patch('/admin/users/'.$host->id.'/earnings-hold', ['earnings_held' => false, 'reason' => 'Reviewed with the bank, legitimate.'])->assertRedirect();

        $after = AdminAuditLog::query()->where('action', 'users.earnings_hold_released')->sole()->after_values;
        $this->assertCount(1, $after['open_payer_disputes']);
        $this->assertSame($disputed->id, $after['open_payer_disputes'][0]['purchaseId']);
        $this->assertSame($payer->id, $after['open_payer_disputes'][0]['payerUserId']);
    }

    public function test_f10_a_release_with_no_open_disputes_records_an_empty_list(): void
    {
        $host = $this->girl('Held Host');
        $host->forceFill(['earnings_held_at' => now(), 'earnings_hold_reason' => 'Refund'])->save();
        $this->loginAs('super-admin');

        $this->patch('/admin/users/'.$host->id.'/earnings-hold', ['earnings_held' => false, 'reason' => 'Reviewed with the bank, legitimate.'])->assertRedirect();

        $this->assertSame([], AdminAuditLog::query()->where('action', 'users.earnings_hold_released')->sole()->after_values['open_payer_disputes']);
    }

    // ---- F11 ----

    public function test_f11_the_cancelled_count_of_the_last_30_days_shows_on_show_and_index(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $make = fn (string $ref, ?\DateTimeInterface $cancelledAt) => WithdrawalRequest::query()->forceCreate([
            'request_reference' => $ref, 'user_id' => $host->id, 'amount_minor' => 50_000, 'currency' => 'INR', 'status' => 'cancelled',
            'idempotency_key' => $ref.'-key-0001', 'cancelled_at' => $cancelledAt,
        ]);
        $make('c1', now()->subDays(2));
        $make('c2', now()->subDays(29));
        $make('c3', now()->subDays(45)); // too old
        $this->loginAs('finance-manager');

        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertInertia(fn (Assert $page) => $page->where('withdrawal.hostCancelledLast30Days', 2));
        $this->get('/admin/withdrawals?status=pending')->assertInertia(fn (Assert $page) => $page
            ->where('withdrawals.data.0.id', $withdrawal->id)->where('withdrawals.data.0.hostCancelledLast30Days', 2)->where('withdrawals.data.0.fundingRiskFlags', 0));
    }

    public function test_the_index_shows_a_risk_count_for_a_flagged_pending_request(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $payer = $this->oldBoy();
        $this->pay($payer, $host, 20_000);
        $this->alert($payer);
        $this->loginAs('finance-manager');

        $this->get('/admin/withdrawals?status=pending')->assertInertia(fn (Assert $page) => $page
            ->where('withdrawals.data.0.id', $withdrawal->id)->where('withdrawals.data.0.fundingRiskFlags', 1));
    }
}
