<?php

declare(strict_types=1);

namespace Tests\Feature\Fraud;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\CallGift;
use App\Models\HostPayoutAccount;
use App\Models\PaymentAlert;
use App\Models\User;
use App\Models\UserRiskSignal;
use App\Services\Fraud\PayoutAccountFingerprintService;
use App\Services\Payments\PaymentAnomalyService;
use App\Services\Referrals\UserRiskSignalRecorder;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\CoinPackageSeeder;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Referrals\Concerns\ReferralFixtures;
use Tests\TestCase;

/** Fix round 3 (B5 to B8): payment-type coverage of host alerts, bank fingerprint, device pruning, margin audit. */
final class FraudRound3Test extends TestCase
{
    use ReferralFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReferrals();
        config(['fraud.host_gift_alerts' => [
            'pair_coins_24h' => ['enabled' => true, 'threshold' => 1000, 'window_minutes' => 1440],
            'host_single_payer_share_7d' => ['enabled' => true, 'min_total_coins' => 1000, 'share_percent' => 80, 'top_two_share_percent' => 95, 'window_minutes' => 10080],
            'new_payer_to_host' => ['enabled' => true, 'threshold' => 500, 'account_age_days' => 7, 'window_minutes' => 1440],
            'host_earnings_spike' => ['enabled' => true, 'min_paise' => 10000, 'multiplier' => 5, 'window_minutes' => 1440],
        ]]);
    }

    private function oldBoy(string $name): User
    {
        $boy = $this->boy($name);
        $boy->forceFill(['created_at' => now()->subYear()])->save();

        return $boy;
    }

    private function giftCoins(User $sender, User $host, int $coins): void
    {
        static $n = 0;
        $call = $this->callSession($sender, $host);
        CallGift::query()->forceCreate(['call_session_id' => $call->id, 'sender_user_id' => $sender->id, 'recipient_user_id' => $host->id, 'coins' => $coins, 'host_paise' => 0, 'idempotency_key' => 'r3-gift-'.(++$n), 'created_at' => now()]);
    }

    /** $minutes call-minute earnings of $rate coins each, paid by $payer. */
    private function callMinutes(User $payer, User $host, int $minutes, int $rate, int $paise = 100): void
    {
        $call = $this->callSession($payer, $host, ['rate_coins_per_minute' => $rate]);
        foreach (range(1, $minutes) as $i) {
            $this->ledgerEntry($host, 'earnings', 'credit', $paise, 'call_minute_earning', (string) $call->id);
        }
    }

    private function alerts(string $rule, User $host): int
    {
        return PaymentAlert::query()->where('rule', $rule)->where('user_id', $host->id)->count();
    }

    // ---- B5 ----

    public function test_b5_call_minute_earnings_count_towards_the_pair_coin_rule(): void
    {
        $host = $this->girl('Host');
        $this->callMinutes($this->oldBoy('Caller'), $host, 2, 400); // 800 coins: below 1000
        app(PaymentAnomalyService::class)->detect();
        $this->assertSame(0, $this->alerts('pair_coins_24h', $host));

        $this->callMinutes(User::query()->where('name', 'Caller')->firstOrFail(), $host, 1, 300); // 1100 coins in total
        app(PaymentAnomalyService::class)->detect();
        $this->assertSame(1, $this->alerts('pair_coins_24h', $host));
    }

    public function test_b5_two_payers_together_can_trip_the_share_rule_while_a_broad_audience_does_not(): void
    {
        $host = $this->girl('Host');
        $this->giftCoins($this->oldBoy('One'), $host, 500);
        $this->callMinutes($this->oldBoy('Two'), $host, 1, 480);
        $this->giftCoins($this->oldBoy('Three'), $host, 20);
        app(PaymentAnomalyService::class)->detect();
        // 500 and 480 of 1000 are 98 percent together; neither alone is 80 percent.
        $this->assertSame(1, $this->alerts('host_single_payer_share_7d', $host));

        $other = $this->girl('Other');
        foreach (['A', 'B', 'C', 'D'] as $name) {
            $this->callMinutes($this->oldBoy($name), $other, 1, 300);
        }
        app(PaymentAnomalyService::class)->detect();
        $this->assertSame(0, $this->alerts('host_single_payer_share_7d', $other));
    }

    public function test_b5_a_new_payer_on_call_minutes_and_an_earnings_spike_from_calls_alert(): void
    {
        $host = $this->girl('Host');
        $this->callMinutes($this->boy('Fresh'), $host, 2, 400, 6_000); // new account, 800 coins, Rs 120
        app(PaymentAnomalyService::class)->detect();

        $this->assertSame(1, $this->alerts('new_payer_to_host', $host));
        $this->assertSame(1, $this->alerts('host_earnings_spike', $host));
    }

    // ---- B6 ----

    public function test_b6_the_bank_fingerprint_ignores_the_branch_and_is_domain_separated(): void
    {
        $one = PayoutAccountFingerprintService::bankFingerprint('1234 5678 9012', 'abcd0123456');
        $this->assertSame(hash_hmac('sha256', 'payout_bank|123456789012|ABCD', (string) config('referrals.signal_key')), $one);
        $this->assertSame($one, PayoutAccountFingerprintService::bankFingerprint('123456789012', 'ABCD0999999'));
        $this->assertNotSame($one, PayoutAccountFingerprintService::bankFingerprint('123456789012', 'WXYZ0123456'));
        $this->assertNotSame(PayoutAccountFingerprintService::fingerprint('123456789012', 'ABCD0123456'), $one);
    }

    private function host(): User
    {
        $host = User::factory()->acceptedHostTerms()->create();
        $host->forceFill(['is_paid_host' => true, 'is_verified' => true])->save();
        $host->profile()->create(['account_type' => 'girl']);

        return $host->fresh();
    }

    private function save(User $host, string $number, string $ifsc): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($host)->postJson('/api/v1/host/payout-account', ['account_holder_name' => 'Holder', 'bank_name' => 'Bank', 'account_number' => $number, 'ifsc_code' => $ifsc])->assertCreated();
    }

    public function test_b6_the_same_account_at_another_branch_is_shared_and_the_save_stores_the_bank_fingerprint(): void
    {
        [$one, $two, $stranger] = [$this->host(), $this->host(), $this->host()];
        $this->save($one, '123456789012', 'ABCD0123456');
        $this->save($two, '123456789012', 'ABCD0999999');
        $this->save($stranger, '555555555555', 'ABCD0123456');

        $this->assertSame(PayoutAccountFingerprintService::bankFingerprint('123456789012', 'ABCD0123456'), HostPayoutAccount::query()->where('user_id', $one->id)->value('bank_fingerprint'));
        $this->assertSame([$two->id], app(PayoutAccountFingerprintService::class)->sharedHostIds($one->id));
        $this->assertSame([$one->id], app(PayoutAccountFingerprintService::class)->sharedHostIds($two->id));
        $this->assertSame([], app(PayoutAccountFingerprintService::class)->sharedHostIds($stranger->id));
    }

    public function test_b6_a_withdrawal_snapshot_of_an_old_account_still_links_hosts_and_the_backfill_fills_it(): void
    {
        [$one, $two] = [$this->host(), $this->host()];
        // Host two later changed accounts; her old request still carries the shared account.
        $this->save($two, '999999999999', 'ZZZZ0123456');
        $request = fn (User $host, string $ref) => DB::table('withdrawal_requests')->insertGetId(['request_reference' => $ref, 'user_id' => $host->id, 'amount_minor' => 50000, 'currency' => 'INR', 'status' => 'completed', 'idempotency_key' => $ref.'-key-000001', 'created_at' => now(), 'updated_at' => now()]);
        $snapshot = fn (int $id) => HostPayoutAccount::query()->getConnection()->table('withdrawal_payout_details')->insert([
            'withdrawal_request_id' => $id, 'account_holder_name' => Crypt::encryptString('H'), 'bank_name' => Crypt::encryptString('B'), 'account_number' => Crypt::encryptString('123456789012'), 'ifsc_code' => Crypt::encryptString('ABCD0123456'), 'is_demo' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $snapshot($request($two, 'old-r3-one'));
        $this->save($one, '123456789012', 'ABCD0123456');

        $this->assertSame([], app(PayoutAccountFingerprintService::class)->sharedHostIds($one->id)); // snapshot not fingerprinted yet
        $this->artisan('payouts:fingerprint-backfill')->assertSuccessful();
        $this->artisan('payouts:fingerprint-backfill')->expectsOutputToContain('0 account(s) fingerprinted')->assertSuccessful();

        $this->assertNotNull(DB::table('withdrawal_payout_details')->value('bank_fingerprint'));
        $this->assertSame([$two->id], app(PayoutAccountFingerprintService::class)->sharedHostIds($one->id));
    }

    // ---- B7 ----

    public function test_b7_device_rows_shared_with_another_account_and_the_first_seen_rows_survive_pruning(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $recorder = app(UserRiskSignalRecorder::class);
        foreach (range(1, 20) as $i) {
            $this->travel(1)->minutes();
            $recorder->record($user->id, UserRiskSignal::DEVICE, "dev-{$i}");
            if ($i === 6) {
                $recorder->record($other->id, UserRiskSignal::DEVICE, 'dev-6'); // a link to another account
            }
        }
        $hash = static fn (string $v): string => (string) UserRiskSignalRecorder::fingerprint(UserRiskSignal::DEVICE, $v);
        $kept = UserRiskSignal::query()->where('user_id', $user->id)->where('kind', UserRiskSignal::DEVICE)->pluck('value_hmac')->all();

        $this->assertContains($hash('dev-6'), $kept); // shared: never pruned
        foreach (['dev-1', 'dev-2', 'dev-3'] as $first) {
            $this->assertContains($hash($first), $kept); // first-seen
        }
        $this->assertContains($hash('dev-20'), $kept);
        $this->assertNotContains($hash('dev-5'), $kept);
        $this->assertNotContains($hash('dev-7'), $kept);
        $this->assertSame(14, count($kept)); // 3 oldest + 10 newest + 1 shared
    }

    // ---- B8 ----

    private function financeAdmin(): AdminUser
    {
        $admin = AdminUser::query()->create(['name' => 'Finance', 'email' => 'finance@round3.example.test', 'password' => Hash::make('correct-horse-battery-staple')]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'super-admin')->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }

    private function settingsPayload(array $overrides = []): array
    {
        return array_replace([
            'reason' => 'Approved finance configuration update.', 'effective_from' => now()->format('Y-m-d H:i:s'),
            'inr_per_coin' => '0.200000', 'coin_active' => true, 'default_host_commission_percent' => '30.00', 'minimum_settlement_minor' => 50000,
            'currency_code' => 'INR', 'sale_tax_configured' => true, 'sale_tax_percent' => '0.00', 'sale_tax_basis' => 'exclusive',
            'razorpay_active' => true, 'razorpay_fee_percent' => '2.0000', 'razorpay_fixed_fee_minor' => 0, 'razorpay_fee_tax_percent' => '18.00',
            'audio_configured' => false, 'audio_cost_minor' => null, 'audio_currency_code' => 'USD', 'audio_currency_minor_digits' => 2,
            'audio_inr_per_currency_unit' => null, 'audio_billable_participants' => 2, 'video_configured' => false, 'video_cost_minor' => null,
            'video_currency_code' => 'USD', 'video_currency_minor_digits' => 2, 'video_inr_per_currency_unit' => null, 'video_billable_participants' => 2,
            'video_tier' => 'standard',
        ], $overrides);
    }

    public function test_b8_a_confirmed_negative_margin_has_its_own_audit_entry_and_a_normal_save_has_none(): void
    {
        $this->seed([AdminAccessSeeder::class, CoinRevenueSettingsSeeder::class, HostCallPlanSeeder::class, CoinPackageSeeder::class]);
        $this->financeAdmin();

        $this->patchJson('/admin/coin-economy/settings', $this->settingsPayload(['inr_per_coin' => '0.250000']))->assertRedirect();
        $this->assertDatabaseMissing('admin_audit_logs', ['action' => 'coin_revenue.negative_margin_confirmed']);

        $this->patchJson('/admin/coin-economy/settings', $this->settingsPayload(['inr_per_coin' => '0.310000']))->assertStatus(422);
        $this->patchJson('/admin/coin-economy/settings', $this->settingsPayload(['inr_per_coin' => '0.310000', 'confirm_negative_margin' => true]))->assertRedirect();
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'coin_revenue.negative_margin_confirmed', 'after_values->confirm_negative_margin' => true, 'after_values->inr_per_coin' => '0.310000', 'after_values->default_host_commission_percent' => '30.00']);
    }

    public function test_b8_a_high_default_commission_setting_does_not_trigger_the_margin_check(): void
    {
        $this->seed([AdminAccessSeeder::class, CoinRevenueSettingsSeeder::class, HostCallPlanSeeder::class, CoinPackageSeeder::class]);
        $this->financeAdmin();

        // Billing never applies finance.default_host_commission_percent (calls and gifts use the host plan's commission snapshot),
        // so even 46 percent (0.092 per coin, above the cheapest pack 0.0909) is no margin risk and needs no confirmation.
        $this->patchJson('/admin/coin-economy/settings', $this->settingsPayload(['default_host_commission_percent' => '46.00']))->assertRedirect();
        $this->assertDatabaseMissing('admin_audit_logs', ['action' => 'coin_revenue.negative_margin_confirmed']);
    }
}
