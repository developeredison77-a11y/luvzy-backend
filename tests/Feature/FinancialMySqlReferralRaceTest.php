<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\Referral;
use App\Models\ReferralCode;
use App\Models\ReferralReward;
use App\Models\ReferralSetting;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\RazorpayWebhookProcessor;
use App\Services\Referrals\ReferralRewardService;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\FinancialMySqlHarness;
use Tests\Feature\Concerns\FinancialMySqlLedger;
use Tests\TestCase;

/**
 * Referral reward races on a real MySQL database (separate PHP processes, Http::fake instead of Razorpay). Run only
 * against an explicitly provisioned, migrated, synthetic local MySQL database (see FinancialMySqlHarness). The database
 * is never reset, so every test creates fresh boys, codes and purchases and asserts per-entity results.
 *
 * Workers given sync_queue run the referral evaluation hook in-process right after their commit (the real settle and
 * refund code path); the test process itself uses a fake queue, so settling there never evaluates.
 */
final class FinancialMySqlReferralRaceTest extends TestCase
{
    use FinancialMySqlHarness;
    use FinancialMySqlLedger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFinancialMySqlHarness();
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => 'mysql_race_key_secret', 'webhook_secret' => 'mysql_race_webhook_secret',
            'business_name' => 'Luvzy', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5,
            'enabled' => true, 'mode' => 'test', 'currency' => 'INR', 'platforms' => ['website' => true, 'android' => false, 'ios' => false],
            'order_expiry_minutes' => 1440,
        ]]);
        Http::fake(['api.razorpay.com/*' => Http::response(['status' => 'captured'])]);
    }

    // ---- (a) two purchases that only together reach Rs 500, settled concurrently --------------------------------------------

    public function test_two_purchases_that_cross_the_threshold_together_settled_at_once_credit_one_reward(): void
    {
        foreach (range(1, 3) as $round) {
            [$referrer, $friend, $referral] = $this->pair();
            $first = $this->purchase($friend, 30000);
            $second = $this->purchase($friend, 25000);
            $paymentA = 'pay_a'.bin2hex(random_bytes(6));
            $paymentB = 'pay_b'.bin2hex(random_bytes(6));

            // Checkout verify of one purchase racing the captured webhook of the other; both run the referral hook in-process.
            $results = $this->race([
                ['rzp-verify', $this->gateway($first, $paymentA) + ['sync_queue' => true]],
                ['rzp-webhook', $this->gateway($second, $paymentB) + ['event_id' => $this->eventId(), 'sync_queue' => true, 'body' => $this->capturedBody($second, $paymentB)]],
            ]);

            $this->assertSame(['ok:paid', 'ok:credited'], $results, 'round '.$round);
            $this->assertSame(CoinPurchase::PAID, $first->fresh()->status);
            $this->assertSame(CoinPurchase::PAID, $second->fresh()->status);
            $this->assertSingleCredit($referral, $referrer, 55000);
            // The sweep (or any later hook) must find nothing left to do and never add a second credit.
            $this->assertSame(ReferralRewardService::UNCHANGED, app(ReferralRewardService::class)->evaluate($referral->id, 'sweep'));
            $this->assertSingleCredit($referral, $referrer, 55000);
        }
    }

    public function test_two_captured_webhooks_for_two_purchases_at_once_credit_one_reward(): void
    {
        [$referrer, $friend, $referral] = $this->pair();
        $first = $this->purchase($friend, 30000);
        $second = $this->purchase($friend, 25000);
        $paymentA = 'pay_a'.bin2hex(random_bytes(6));
        $paymentB = 'pay_b'.bin2hex(random_bytes(6));

        $results = $this->race([
            ['rzp-webhook', $this->gateway($first, $paymentA) + ['event_id' => $this->eventId(), 'sync_queue' => true, 'body' => $this->capturedBody($first, $paymentA)]],
            ['rzp-webhook', $this->gateway($second, $paymentB) + ['event_id' => $this->eventId(), 'sync_queue' => true, 'body' => $this->capturedBody($second, $paymentB)]],
        ]);

        $this->assertSame(['ok:credited', 'ok:credited'], $results);
        $this->assertSingleCredit($referral, $referrer, 55000);
    }

    // ---- (b) two evaluations of the same referral ---------------------------------------------------------------------------

    public function test_two_concurrent_evaluations_of_one_referral_credit_one_reward(): void
    {
        [$referrer, $friend, $referral] = $this->pair();
        $this->settle($this->purchase($friend, 50000));
        $this->assertNull(ReferralReward::query()->where('referral_id', $referral->id)->first(), 'Settling in the test process only queued the evaluation (fake queue).');

        $results = $this->race([
            ['referral-evaluate', ['referral_id' => $referral->id]],
            ['referral-evaluate', ['referral_id' => $referral->id]],
        ]);

        sort($results);
        $this->assertSame(['ok:credited', 'ok:unchanged'], $results);
        $this->assertSingleCredit($referral, $referrer, 50000);
    }

    // ---- (c) two friends of one referrer racing the monthly cap -------------------------------------------------------------

    public function test_two_friends_qualifying_together_at_cap_minus_one_credit_exactly_the_cap(): void
    {
        $setting = ReferralSetting::current();
        $original = $setting->monthly_cap;
        $setting->forceFill(['monthly_cap' => 2])->save();
        try {
            $referrer = $this->boy();
            $code = $this->code($referrer);
            // One reward already counts in this month: cap - 1.
            $prior = $this->referralFor($referrer, $code);
            $this->settle($this->purchase(User::query()->findOrFail($prior->referred_user_id), 50000));
            $this->assertSame(ReferralRewardService::CREDITED, app(ReferralRewardService::class)->evaluate($prior->id, 'seed'));
            $this->assertSame(500, $this->balanceOf($referrer));

            $one = $this->referralFor($referrer, $code);
            $two = $this->referralFor($referrer, $code);
            $this->settle($this->purchase(User::query()->findOrFail($one->referred_user_id), 50000));
            $this->settle($this->purchase(User::query()->findOrFail($two->referred_user_id), 50000));

            $results = $this->race([
                ['referral-evaluate', ['referral_id' => $one->id]],
                ['referral-evaluate', ['referral_id' => $two->id]],
            ]);

            sort($results);
            $this->assertSame(['ok:credited', 'ok:held'], $results);
            $rewards = ReferralReward::query()->whereIn('referral_id', [$one->id, $two->id])->get();
            $this->assertCount(2, $rewards);
            $statuses = $rewards->pluck('status')->all();
            sort($statuses);
            $this->assertSame([ReferralReward::CREDITED, ReferralReward::PENDING_REVIEW], $statuses);
            $held = $rewards->firstWhere('status', ReferralReward::PENDING_REVIEW);
            $this->assertContains(ReferralReward::HOLD_MONTHLY_CAP, $held->hold_reasons);
            $keys = $rewards->map(fn (ReferralReward $reward): string => 'referral-reward:'.$reward->id)->all();
            $this->assertSame(1, WalletLedgerEntry::query()->whereIn('idempotency_key', $keys)->count(), 'Only one of the two rewards reached the wallet.');
            $this->assertSame(0, WalletLedgerEntry::query()->where('idempotency_key', 'referral-reward:'.$held->id)->count());
            $this->assertSame(1000, $this->balanceOf($referrer), 'Prior 500 + exactly one new 500: the cap of 2.');
            $this->assertSame(2, $this->ledgerCount($referrer, ['reference_type' => 'referral_reward']));
            $this->assertConserved($referrer, 0);
        } finally {
            ReferralSetting::current()->forceFill(['monthly_cap' => $original])->save();
        }
    }

    // ---- (d) refund after the credit racing an evaluation -------------------------------------------------------------------

    public function test_a_refund_after_the_credit_racing_an_evaluation_reverses_once_and_never_goes_negative(): void
    {
        [$referrer, $friend, $referral] = $this->pair();
        $purchase = $this->creditedAndRewarded($friend, $referral, $referrer);

        $results = $this->race([
            ['rzp-webhook', $this->gateway($purchase, (string) $purchase->provider_payment_id) + ['event_id' => $this->eventId(), 'sync_queue' => true, 'body' => $this->refundBody($purchase)]],
            ['referral-evaluate', ['referral_id' => $referral->id]],
        ]);

        $this->assertSame('ok:refunded', $results[0]);
        $this->assertContains($results[1], ['ok:unchanged', 'ok:reversed', 'ok:case_opened']);
        // The refund webhook's own hook ran after its commit, so the reversal is in place without any further run.
        $this->assertSingleReversal($referral, $referrer, reversed: 500, shortfall: 0);
        $this->assertSame(ReferralRewardService::UNCHANGED, app(ReferralRewardService::class)->evaluate($referral->id, 'sweep'));
        $this->assertSingleReversal($referral, $referrer, reversed: 500, shortfall: 0);
        $this->assertSame(50000, (int) $purchase->fresh()->refunded_minor);
    }

    public function test_a_refund_racing_an_evaluation_after_the_reward_was_spent_records_the_shortfall(): void
    {
        [$referrer, $friend, $referral] = $this->pair();
        $purchase = $this->creditedAndRewarded($friend, $referral, $referrer);
        $wallets = app(MemberWalletService::class);
        $wallets->debit($wallets->coinWallet($referrer->id), 300, 'ref-spend-'.bin2hex(random_bytes(6)), 'call_minute', '1', 'Call');
        $this->assertSame(200, $this->balanceOf($referrer));

        $results = $this->race([
            ['referral-evaluate', ['referral_id' => $referral->id]],
            ['rzp-webhook', $this->gateway($purchase, (string) $purchase->provider_payment_id) + ['event_id' => $this->eventId(), 'sync_queue' => true, 'body' => $this->refundBody($purchase)]],
        ]);

        $this->assertSame('ok:refunded', $results[1]);
        $this->assertSingleReversal($referral, $referrer, reversed: 200, shortfall: 300);
        $this->assertSame(ReferralRewardService::UNCHANGED, app(ReferralRewardService::class)->evaluate($referral->id, 'sweep'));
        $this->assertSingleReversal($referral, $referrer, reversed: 200, shortfall: 300);
    }

    public function test_two_refund_events_for_one_payment_at_once_debit_the_reward_once(): void
    {
        [$referrer, $friend, $referral] = $this->pair();
        $purchase = $this->creditedAndRewarded($friend, $referral, $referrer);
        $paymentId = (string) $purchase->provider_payment_id;

        $results = $this->race([
            ['rzp-webhook', $this->gateway($purchase, $paymentId) + ['event_id' => $this->eventId(), 'sync_queue' => true, 'body' => $this->refundBody($purchase, 'rfnd_same')]],
            ['rzp-webhook', $this->gateway($purchase, $paymentId) + ['event_id' => $this->eventId(), 'sync_queue' => true, 'body' => $this->refundBody($purchase, 'rfnd_same')]],
        ]);

        $this->assertCount(2, $results);
        $this->assertSingleReversal($referral, $referrer, reversed: 500, shortfall: 0);
    }

    // ---- helpers ------------------------------------------------------------------------------------------------------------

    /** @return array{0: User, 1: User, 2: Referral} */
    private function pair(): array
    {
        $referrer = $this->boy();
        $friend = $this->boy();

        return [$referrer, $friend, $this->referralFor($referrer, $this->code($referrer), $friend)];
    }

    private function code(User $referrer): ReferralCode
    {
        $code = ReferralCode::query()->where('user_id', $referrer->id)->first();
        if ($code === null) {
            $code = (new ReferralCode)->forceFill(['user_id' => $referrer->id, 'code' => strtoupper(bin2hex(random_bytes(4))), 'is_active' => true]);
            $code->save();
        }

        return $code;
    }

    private function referralFor(User $referrer, ReferralCode $code, ?User $friend = null): Referral
    {
        $friend ??= $this->boy();
        $referral = (new Referral)->forceFill([
            'referral_code_id' => $code->id, 'referrer_user_id' => $referrer->id, 'referred_user_id' => $friend->id,
            'referrer_account_type' => 'boy', 'referred_account_type' => 'boy', 'source' => Referral::SOURCE_APP,
        ]);
        $referral->save();

        return $referral->fresh();
    }

    /** A created Razorpay order (test mode) of the given amount, ready to be settled. */
    private function purchase(User $user, int $amountMinor): CoinPurchase
    {
        $suffix = bin2hex(random_bytes(6));
        $coins = intdiv($amountMinor, 20);
        $package = CoinPackage::query()->create([
            'code' => 'FIN'.strtoupper(bin2hex(random_bytes(5))), 'name' => 'Referral race', 'coin_amount' => $coins, 'bonus_coins' => 0, 'price_minor' => $amountMinor,
            'currency_code' => 'INR', 'is_active' => true, 'display_order' => 999,
        ]);

        return CoinPurchase::query()->forceCreate([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => $coins, 'bonus_coins' => 0, 'total_coins' => $coins, 'amount_minor' => $amountMinor, 'currency' => 'INR',
            'idempotency_key' => 'rzp-seed-'.$suffix, 'provider' => 'razorpay', 'provider_order_id' => 'order_'.$suffix,
            'mode' => 'test', 'platform' => 'website', 'status' => CoinPurchase::CREATED,
        ]);
    }

    /** Settles the purchase in this process through the real webhook path (the queue is faked, so no evaluation runs). */
    private function settle(CoinPurchase $purchase): CoinPurchase
    {
        $paymentId = 'pay_'.bin2hex(random_bytes(6));
        $this->assertSame('credited', app(RazorpayWebhookProcessor::class)->process($this->eventId(), $this->capturedBody($purchase, $paymentId)));
        $purchase = $purchase->fresh();
        $this->assertSame(CoinPurchase::PAID, $purchase->status);

        return $purchase;
    }

    /** A Rs 500 purchase settled and the reward credited, the referrer at 500 coins. */
    private function creditedAndRewarded(User $friend, Referral $referral, User $referrer): CoinPurchase
    {
        $purchase = $this->settle($this->purchase($friend, 50000));
        $this->assertSame(ReferralRewardService::CREDITED, app(ReferralRewardService::class)->evaluate($referral->id, 'seed'));
        $this->assertSame(500, $this->balanceOf($referrer));

        return $purchase;
    }

    private function assertSingleCredit(Referral $referral, User $referrer, int $qualifyingMinor): void
    {
        $reward = ReferralReward::query()->where('referral_id', $referral->id)->sole();
        $this->assertSame(ReferralReward::CREDITED, $reward->status);
        $this->assertSame(500, (int) $reward->coins);
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'referral-reward:'.$reward->id)->count());
        $this->assertSame(1, $this->ledgerCount($referrer, ['reference_type' => 'referral_reward']));
        $this->assertSame(500, $this->ledgerSum($referrer, ['reference_type' => 'referral_reward']));
        $this->assertSame(500, $this->balanceOf($referrer));
        $this->assertSame($qualifyingMinor, (int) $referral->fresh()->qualifying_minor);
        $this->assertSame(Referral::QUALIFIED, $referral->fresh()->status);
        $this->assertConserved($referrer, 0);
    }

    private function assertSingleReversal(Referral $referral, User $referrer, int $reversed, int $shortfall): void
    {
        $reward = ReferralReward::query()->where('referral_id', $referral->id)->sole();
        $this->assertSame(ReferralReward::REVERSED, $reward->status);
        $this->assertSame($reversed, (int) $reward->reversed_units);
        $this->assertSame($shortfall, (int) $reward->reversal_shortfall);
        $this->assertSame(ReferralReward::CASE_OPEN, $reward->case_status);
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'referral-reward:'.$reward->id)->count(), 'One credit, ever.');
        $this->assertSame($reversed > 0 ? 1 : 0, WalletLedgerEntry::query()->where('idempotency_key', 'referral-reward:'.$reward->id.':reversal')->count());
        $this->assertSame($reversed, $this->ledgerSum($referrer, ['reference_type' => 'referral_reward_reversal']));
        $this->assertSame(0, $this->balanceOf($referrer), 'The reward is taken back up to the balance; the wallet is never negative.');
        $this->assertSame(500, $this->ledgerSum($referrer, ['reference_type' => 'referral_reward']));
        $this->assertConserved($referrer, 0);
    }

    /** @return array<string, mixed> */
    private function gateway(CoinPurchase $purchase, string $paymentId): array
    {
        return ['purchase_id' => $purchase->id, 'payment_id' => $paymentId, 'order_id' => (string) $purchase->provider_order_id, 'amount' => (int) $purchase->amount_minor, 'payment_status' => 'captured'];
    }

    private function eventId(): string
    {
        return 'evt_'.bin2hex(random_bytes(8));
    }

    /** @return array<string, mixed> */
    private function capturedBody(CoinPurchase $purchase, string $paymentId): array
    {
        return ['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => [
            'id' => $paymentId, 'order_id' => $purchase->provider_order_id, 'amount' => (int) $purchase->amount_minor, 'currency' => 'INR', 'status' => 'captured',
        ]]]];
    }

    /** @return array<string, mixed> */
    private function refundBody(CoinPurchase $purchase, ?string $refundId = null): array
    {
        $paymentId = (string) $purchase->provider_payment_id;
        $amount = (int) $purchase->amount_minor;

        return ['event' => 'refund.processed', 'payload' => [
            'refund' => ['entity' => ['id' => $refundId ?? 'rfnd_'.bin2hex(random_bytes(6)), 'payment_id' => $paymentId, 'amount' => $amount, 'currency' => 'INR', 'status' => 'processed']],
            'payment' => ['entity' => ['id' => $paymentId, 'order_id' => $purchase->provider_order_id, 'amount' => $amount, 'currency' => 'INR', 'status' => 'refunded']],
        ]];
    }
}
