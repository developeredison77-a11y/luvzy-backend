<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\HostCallPlan;
use App\Models\HostPayoutAccount;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Models\WithdrawalRequest;
use App\Services\Admin\WithdrawalReviewService;
use App\Services\Admin\WithdrawalRiskPresenter;
use App\Services\HostWithdrawalService;
use App\Services\Payments\CoinPurchaseService;
use App\Services\Wallet\MemberWalletService;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Coin and earnings protections found by the strict security review: refund / chargeback holds, demo purchases off
 * outside local machines, price confirmation, separation of duties, separate rate limits, payout verification.
 */
final class MoneyHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'money_hardening_webhook_secret';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => 'money_hardening_key_secret', 'webhook_secret' => self::WEBHOOK_SECRET,
            'business_name' => 'Luvzy', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5,
            'enabled' => true, 'mode' => 'test', 'currency' => 'INR', 'platforms' => ['website' => true, 'android' => false, 'ios' => false],
        ]]);
        $this->seed([HostCallPlanSeeder::class, AdminAccessSeeder::class]);
        HostCallPlan::query()->where('slug', 'friendly')->update(['chat_message_limit' => 2, 'chat_coins_per_package' => 10, 'commission_percentage' => '30.00']);
    }

    protected function tearDown(): void
    {
        WalletAccount::clearBootedModels();
        WalletLedgerEntry::clearBootedModels();
        parent::tearDown();
    }

    public function test_a_refund_after_the_coins_were_spent_holds_the_paid_girl_and_blocks_her_withdrawals(): void
    {
        [$boy, $girl, $conversation, $purchase] = $this->boySpentPaidCoinsOn();

        $this->webhook($this->refundBody('rfnd_1', 'pay_1', 'order_1', 2000), 'evt_refund_1')->assertOk();

        $this->assertNotNull($girl->fresh()->earnings_held_at);
        $this->assertSame('refunded', $purchase->fresh()->status);
        $this->assertGreaterThan(0, $purchase->fresh()->clawback_shortfall);
        $checks = collect(app(HostWithdrawalService::class)->eligibility($girl->fresh())['checks'])->keyBy('key');
        $this->assertFalse($checks['earnings_review']['passed']);
    }

    public function test_a_chargeback_freezes_the_buyer_and_holds_the_girl_but_a_won_dispute_changes_nothing(): void
    {
        [$boy, $girl, $conversation] = $this->boySpentPaidCoinsOn();
        $this->send($boy, $conversation, 'm3');
        $this->send($boy, $conversation, 'm4');

        $this->webhook($this->disputeBody('payment.dispute.won', 'disp_w', 'pay_1'), 'evt_dispute_won')->assertOk();
        $this->assertNull($girl->fresh()->earnings_held_at);

        $this->webhook($this->disputeBody('payment.dispute.created', 'disp_1', 'pay_1'), 'evt_dispute_1')->assertOk();

        $this->assertNotNull($girl->fresh()->earnings_held_at);
        $this->assertNotNull($boy->fresh()->coin_spending_paused_at);
        // His wallet itself stays on: only spending pauses.
        $this->assertTrue((bool) WalletAccount::query()->where('user_id', $boy->id)->where('asset_type', 'coins')->value('is_active'));
        Sanctum::actingAs($boy);
        $before = $this->coins($boy);
        $this->postJson("/api/v1/chat/conversations/{$conversation}/extensions", ['idempotency_key' => 'pack-after-dispute-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('coins');
        $this->assertSame($before, $this->coins($boy));

        // While paused he can still buy coins (no money taken without coins), and a refund clawback still applies.
        CoinPurchase::query()->forceCreate([
            'user_id' => $boy->id, 'coin_package_id' => $this->package()->id, 'package_name' => 'Starter', 'package_code' => 'STARTER',
            'coin_amount' => 100, 'bonus_coins' => 10, 'total_coins' => 110, 'amount_minor' => 2000, 'currency' => 'INR',
            'idempotency_key' => 'hardening-purchase-paused', 'provider' => 'razorpay', 'provider_order_id' => 'order_2', 'status' => 'created',
        ]);
        $this->webhook($this->capturedBody('order_2', 'pay_2'), 'evt_paid_2')->assertOk();
        $this->assertSame($before + 110, $this->coins($boy));
        $this->webhook($this->refundBody('rfnd_2', 'pay_2', 'order_2', 2000), 'evt_refund_2')->assertOk();
        $this->assertSame($before, $this->coins($boy));

        // He wins the dispute: spending resumes on its own.
        $this->webhook($this->disputeBody('payment.dispute.won', 'disp_1', 'pay_1'), 'evt_dispute_1_won')->assertOk();
        $this->assertNull($boy->fresh()->coin_spending_paused_at);
        // Her earnings hold stays until an administrator reviews it.
        $this->assertNotNull($girl->fresh()->earnings_held_at);
    }

    public function test_a_won_dispute_does_not_lift_a_pause_an_admin_set_by_hand(): void
    {
        [$boy] = $this->boySpentPaidCoinsOn();
        $boy->forceFill(['coin_spending_paused_at' => now(), 'coin_spending_pause_reason' => 'Suspicious activity under review.'])->save();

        $this->webhook($this->disputeBody('payment.dispute.won', 'disp_x', 'pay_1'), 'evt_dispute_x_won')->assertOk();

        $this->assertNotNull($boy->fresh()->coin_spending_paused_at);
        $this->assertSame('Suspicious activity under review.', $boy->fresh()->coin_spending_pause_reason);
    }

    public function test_an_admin_can_resume_a_paused_buyer_and_it_is_audited(): void
    {
        $boy = $this->member('boy', 'Arjun');
        $boy->forceFill(['coin_spending_paused_at' => now(), 'coin_spending_pause_reason' => 'Chargeback'])->save();

        $this->actingAsAdmin($this->admin('customer-support'))->patch("/admin/users/{$boy->id}/coin-spending", ['coin_spending_paused' => false, 'reason' => 'Chargeback resolved with the bank.'])->assertForbidden();
        $this->actingAsAdmin($this->admin('finance-manager'))->patch("/admin/users/{$boy->id}/coin-spending", ['coin_spending_paused' => false, 'reason' => 'Chargeback resolved with the bank.'])->assertRedirect();

        $this->assertNull($boy->fresh()->coin_spending_paused_at);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'users.coin_spending_resumed', 'subject_id' => (string) $boy->id]);
    }

    public function test_an_admin_cannot_approve_a_held_girls_withdrawal_until_the_hold_is_released_with_a_reason(): void
    {
        [, $girl] = $this->boySpentPaidCoinsOn();
        $withdrawal = $this->pendingWithdrawal($girl);
        $girl->forceFill(['earnings_held_at' => now(), 'earnings_hold_reason' => 'Chargeback'])->save();
        $finance = $this->admin('finance-manager');

        try {
            app(WithdrawalReviewService::class)->transition(Request::create('/'), $finance, $withdrawal, 'approved', 'Reviewed and approved.');
            $this->fail('A held host must not be paid out.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('on hold', (string) collect($exception->errors())->flatten()->first());
        }
        $this->assertSame('pending', $withdrawal->fresh()->status);

        // Only an admin who may approve withdrawals can release, with a reason, and it is audited.
        $this->actingAsAdmin($this->admin('customer-support'))->patch("/admin/users/{$girl->id}/earnings-hold", ['earnings_held' => false, 'reason' => 'Payment reviewed, fine.'])->assertForbidden();
        $this->actingAsAdmin($finance)->patch("/admin/users/{$girl->id}/earnings-hold", ['earnings_held' => false, 'reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAsAdmin($finance)->patch("/admin/users/{$girl->id}/earnings-hold", ['earnings_held' => false, 'reason' => 'Payment reviewed with the bank, legitimate.'])->assertRedirect();
        $this->assertNull($girl->fresh()->earnings_held_at);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'users.earnings_hold_released', 'subject_id' => (string) $girl->id]);

        // The new boy account that just paid her is a funding-risk warning: the approver confirms it.
        app(WithdrawalReviewService::class)->transition(Request::create('/'), $finance, $withdrawal, 'approved', 'Reviewed and approved.', acknowledgeFundingRisk: true, seenFundingFlags: WithdrawalRiskPresenter::flagsHash(app(WithdrawalRiskPresenter::class)->panel((int) $girl->id)['flags']));
        $this->assertSame('approved', $withdrawal->fresh()->status);
    }

    public function test_the_admin_who_credited_earnings_by_hand_cannot_approve_paying_them_out(): void
    {
        [, $girl] = $this->boySpentPaidCoinsOn();
        $withdrawal = $this->pendingWithdrawal($girl);
        $finance = $this->admin('finance-manager');
        $wallet = app(MemberWalletService::class)->earningsWallet($girl);
        WalletLedgerEntry::query()->forceCreate([
            'wallet_account_id' => $wallet->id, 'direction' => 'credit', 'units' => 50000, 'balance_after' => (int) $wallet->balance_units + 50000,
            'idempotency_key' => 'admin-adjustment-'.Str::uuid(), 'reference_type' => 'admin_adjustment', 'reference_id' => 'manual', 'reason' => 'Goodwill credit.',
            'admin_user_id' => $finance->id,
        ]);

        $this->expectException(ValidationException::class);
        app(WithdrawalReviewService::class)->transition(Request::create('/'), $finance, $withdrawal, 'approved', 'Approving my own credit.');
    }

    public function test_demo_coin_purchases_are_impossible_outside_local_machines_whatever_the_setting(): void
    {
        config(['services.coin_purchases.dummy_enabled' => true]);
        $this->assertTrue(CoinPurchaseService::demoPurchasesEnabled());
        $boy = $this->member('boy', 'Buyer');
        $package = $this->package();

        $this->app->detectEnvironment(fn (): string => 'production');
        $this->assertFalse(CoinPurchaseService::demoPurchasesEnabled());
        Sanctum::actingAs($boy);
        $this->getJson('/api/v1/wallet')->assertOk()->assertJsonPath('data.payments.dummy_enabled', false);
        $this->postJson('/api/v1/wallet/demo-purchases', ['package_id' => $package->id, 'idempotency_key' => 'demo-in-production-01'])->assertStatus(503);
        $this->assertSame(0, $this->coins($boy));
    }

    public function test_a_pack_is_refused_when_the_price_changed_since_the_boy_saw_it(): void
    {
        [$boy, $girl, $conversation] = $this->boySpentPaidCoinsOn();
        $this->send($boy, $conversation, 'm3');
        $this->send($boy, $conversation, 'm4');
        HostCallPlan::query()->where('slug', 'friendly')->update(['chat_coins_per_package' => 25]);
        $coins = $this->coins($boy);

        Sanctum::actingAs($boy);
        $this->postJson("/api/v1/chat/conversations/{$conversation}/extensions", ['idempotency_key' => 'pack-price-changed-1', 'expected_coins' => 10])
            ->assertStatus(409)->assertJsonPath('message', 'The message package now costs 25 coins. Check the new price and try again.');
        $this->assertSame($coins, $this->coins($boy));
        $this->postJson("/api/v1/chat/conversations/{$conversation}/extensions", ['idempotency_key' => 'pack-price-changed-2', 'expected_coins' => 25])->assertOk();
        $this->assertSame($coins - 25, $this->coins($boy));
    }

    public function test_sending_messages_does_not_use_up_the_pack_purchase_limit(): void
    {
        [$boy, , $conversation] = $this->boySpentPaidCoinsOn(packs: 0);
        HostCallPlan::query()->where('slug', 'friendly')->update(['chat_message_limit' => 8]);
        // A fresh pair so the higher limit applies from the start.
        $girl = $this->member('girl', 'Tara', ['host_call_plan_id' => HostCallPlan::query()->where('slug', 'friendly')->value('id'), 'is_paid_host' => true]);
        Sanctum::actingAs($boy);
        $chat = (int) $this->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])->assertOk()->json('data.id');
        foreach (range(1, 8) as $i) {
            $this->send($boy, $chat, 'burst-'.$i);
        }

        $this->postJson("/api/v1/chat/conversations/{$chat}/extensions", ['idempotency_key' => 'pack-after-burst-01'])->assertOk();
    }

    public function test_payout_verification_and_plan_interval_cannot_be_set_loosely(): void
    {
        $account = new HostPayoutAccount(['user_id' => 1, 'verification_status' => 'verified', 'verified_at' => now()]);
        $this->assertNull($account->verification_status);
        $this->assertNull($account->verified_at);

        $this->actingAsAdmin($this->admin('super-admin'))->from('/admin/host-plans')
            ->patch('/admin/host-plans/settings', ['minimum_change_interval_days' => 0, 'chat_low_message_warning_threshold' => 3, 'reason' => 'Let hosts change any time.'])
            ->assertSessionHasErrors('minimum_change_interval_days');
    }

    /** @return array{0: User, 1: User, 2: int, 3: CoinPurchase} boy paid via Razorpay, used the free messages and bought packs */
    private function boySpentPaidCoinsOn(int $packs = 1): array
    {
        $boy = $this->member('boy', 'Arjun');
        $girl = $this->member('girl', 'Meera', ['host_call_plan_id' => HostCallPlan::query()->where('slug', 'friendly')->value('id'), 'is_paid_host' => true]);
        $purchase = CoinPurchase::query()->forceCreate([
            'user_id' => $boy->id, 'coin_package_id' => $this->package()->id, 'package_name' => 'Starter', 'package_code' => 'STARTER',
            'coin_amount' => 100, 'bonus_coins' => 10, 'total_coins' => 110, 'amount_minor' => 2000, 'currency' => 'INR',
            'idempotency_key' => 'hardening-purchase-'.Str::random(8), 'provider' => 'razorpay', 'provider_order_id' => 'order_1', 'status' => 'created',
        ]);
        $this->webhook($this->capturedBody('order_1', 'pay_1'), 'evt_paid_1')->assertOk();
        $this->assertSame(110, $this->coins($boy));

        Sanctum::actingAs($boy);
        $conversation = (int) $this->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])->assertOk()->json('data.id');
        $this->send($boy, $conversation, 'm1');
        $this->send($boy, $conversation, 'm2');
        for ($n = 1; $n <= $packs; $n++) {
            Sanctum::actingAs($boy);
            $this->postJson("/api/v1/chat/conversations/{$conversation}/extensions", ['idempotency_key' => 'hardening-pack-'.$n.'-'.Str::random(6)])->assertOk();
        }

        return [$boy, $girl, $conversation, $purchase->fresh()];
    }

    private function send(User $from, int $conversation, string $key): void
    {
        Sanctum::actingAs($from);
        $this->postJson("/api/v1/chat/conversations/{$conversation}/messages", ['body' => 'Hello there', 'idempotency_key' => str_pad('hardening-'.$key.'-'.$conversation.'-', 24, 'x')])->assertCreated();
    }

    private function pendingWithdrawal(User $girl): WithdrawalRequest
    {
        $payout = HostPayoutAccount::query()->forceCreate([
            'user_id' => $girl->id, 'account_holder_name' => 'Meera', 'bank_name' => 'Example Bank', 'account_number' => '123456789012',
            'account_number_last4' => '9012', 'ifsc_code' => 'ABCD0123456', 'verification_status' => 'verified', 'verified_at' => now(),
        ]);

        return WithdrawalRequest::query()->forceCreate([
            'request_reference' => (string) Str::uuid(), 'user_id' => $girl->id, 'amount_minor' => 50, 'currency' => 'INR', 'status' => 'pending',
            'idempotency_key' => 'withdrawal-'.Str::random(10), 'payout_account_id' => $payout->id,
        ]);
    }

    private function admin(string $role): AdminUser
    {
        $admin = AdminUser::query()->create(['name' => 'Admin '.$role, 'email' => $role.'-'.Str::random(5).'@hardening.example.test', 'password' => Hash::make('correct-horse-battery-staple')]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $role)->value('id'));

        return $admin->fresh();
    }

    private function package(): CoinPackage
    {
        return CoinPackage::query()->first() ?? CoinPackage::query()->create([
            'code' => 'STARTER', 'name' => 'Starter', 'coin_amount' => 100, 'bonus_coins' => 10, 'price_minor' => 2000,
            'currency_code' => 'INR', 'is_active' => true, 'display_order' => 1, 'promotional_label' => null,
        ]);
    }

    private function coins(User $user): int
    {
        return (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->value('balance_units');
    }

    /** @param array<string, mixed> $extra */
    private function member(string $type, string $name, array $extra = []): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['name' => $name]);
        $user->forceFill(['status' => 'active', 'is_verified' => true, 'presence_status' => 'online', 'chat_enabled' => true, ...$extra])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);

        return $user->refresh();
    }

    private function capturedBody(string $orderId, string $paymentId): string
    {
        return json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => ['id' => $paymentId, 'order_id' => $orderId, 'amount' => 2000, 'currency' => 'INR', 'status' => 'captured']]]], JSON_THROW_ON_ERROR);
    }

    private function refundBody(string $refundId, string $paymentId, string $orderId, int $amount): string
    {
        return json_encode(['event' => 'refund.processed', 'payload' => [
            'refund' => ['entity' => ['id' => $refundId, 'payment_id' => $paymentId, 'amount' => $amount, 'currency' => 'INR', 'status' => 'processed', 'notes' => []]],
            'payment' => ['entity' => ['id' => $paymentId, 'order_id' => $orderId, 'amount' => 2000, 'currency' => 'INR', 'status' => 'refunded']],
        ]], JSON_THROW_ON_ERROR);
    }

    private function disputeBody(string $event, string $disputeId, string $paymentId): string
    {
        $status = match ($event) {
            'payment.dispute.won' => 'won', 'payment.dispute.lost' => 'lost', default => 'open'
        };

        return json_encode(['event' => $event, 'payload' => [
            'payment' => ['entity' => ['id' => $paymentId, 'amount' => 2000, 'currency' => 'INR', 'status' => 'captured']],
            'dispute' => ['entity' => ['id' => $disputeId, 'payment_id' => $paymentId, 'amount' => 2000, 'currency' => 'INR', 'status' => $status, 'phase' => 'chargeback']],
        ]], JSON_THROW_ON_ERROR);
    }

    private function webhook(string $body, string $eventId): TestResponse
    {
        return $this->call('POST', '/api/v1/payments/razorpay/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_RAZORPAY_EVENT_ID' => $eventId,
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, self::WEBHOOK_SECRET),
        ], $body);
    }
}
