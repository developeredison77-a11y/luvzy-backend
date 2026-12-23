<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Jobs\CollectPaymentRiskSignals;
use App\Jobs\EvaluateReferral;
use App\Models\CoinPurchase;
use App\Models\ReferralReward;
use App\Models\UserRiskSignal;
use App\Services\Payments\CoinPurchaseService;
use App\Services\Payments\RefundSettlementService;
use App\Services\Referrals\PaymentRiskSignalCollector;
use App\Services\Referrals\ReferralHooks;
use App\Services\Referrals\ReferralRewardService;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Feature\Referrals\Concerns\ReferralFixtures;
use Tests\TestCase;

final class ReferralHooksTest extends TestCase
{
    use ReferralFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReferrals();
    }

    private function assertNothingQueued(): void
    {
        Queue::assertNotPushed(EvaluateReferral::class);
        Queue::assertNotPushed(CollectPaymentRiskSignals::class);
    }

    public function test_a_referred_buyers_purchase_queues_an_evaluation_after_commit(): void
    {
        Queue::fake([EvaluateReferral::class, CollectPaymentRiskSignals::class]);
        $referral = $this->referral();
        $purchase = $this->paid($referral->referred, 1000);

        DB::transaction(function () use ($purchase): void {
            app(ReferralHooks::class)->purchaseChanged($purchase->user_id, $purchase->id, 'refund');
            $this->assertNothingQueued();
        });

        Queue::assertPushed(EvaluateReferral::class, fn (EvaluateReferral $job): bool => $job->referralId === $referral->id && $job->trigger === 'refund');
        Queue::assertNotPushed(CollectPaymentRiskSignals::class);
    }

    public function test_a_rolled_back_transaction_queues_nothing(): void
    {
        Queue::fake([EvaluateReferral::class, CollectPaymentRiskSignals::class]);
        $referral = $this->referral();
        $purchase = $this->paid($referral->referred, 1000);

        try {
            DB::transaction(function () use ($purchase): void {
                app(ReferralHooks::class)->purchaseChanged($purchase->user_id, $purchase->id, 'settled');
                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
        }

        $this->assertNothingQueued();
    }

    public function test_settling_also_collects_payment_signals_for_a_referred_buyer_and_a_referrer(): void
    {
        Queue::fake([EvaluateReferral::class, CollectPaymentRiskSignals::class]);
        $referral = $this->referral();
        $friendPurchase = $this->paid($referral->referred, 1000);
        $referrerPurchase = $this->paid($referral->referrer, 1000);
        $stranger = $this->paid($this->boy('Stranger'), 1000);
        $hooks = app(ReferralHooks::class);

        $hooks->purchaseChanged($friendPurchase->user_id, $friendPurchase->id, 'settled');
        $hooks->purchaseChanged($referrerPurchase->user_id, $referrerPurchase->id, 'settled');
        $hooks->purchaseChanged($stranger->user_id, $stranger->id, 'settled');

        Queue::assertPushed(CollectPaymentRiskSignals::class, 2);
        Queue::assertPushed(CollectPaymentRiskSignals::class, fn (CollectPaymentRiskSignals $job): bool => $job->purchaseId === $friendPurchase->id);
        Queue::assertPushed(EvaluateReferral::class, 1);
    }

    public function test_buyers_without_a_referral_and_missing_buyers_queue_nothing(): void
    {
        Queue::fake([EvaluateReferral::class, CollectPaymentRiskSignals::class]);
        $stranger = $this->paid($this->boy('Stranger'), 1000);

        app(ReferralHooks::class)->purchaseChanged($stranger->user_id, $stranger->id, 'refund');
        app(ReferralHooks::class)->purchaseChanged(null, $stranger->id, 'refund');

        $this->assertNothingQueued();
    }

    public function test_the_hook_never_throws_when_dispatching_fails(): void
    {
        Exceptions::fake();
        $referral = $this->referral();
        $purchase = $this->paid($referral->referred, 1000);
        $this->app->bind(Dispatcher::class, fn () => throw new RuntimeException('bus down'));

        app(ReferralHooks::class)->purchaseChanged($purchase->user_id, $purchase->id, 'refund');

        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'bus down');
    }

    public function test_the_hook_never_throws_when_the_lookup_fails(): void
    {
        Exceptions::fake();
        $purchase = $this->paid($this->boy('Friend'), 1000);
        Schema::disableForeignKeyConstraints();
        Schema::drop('referral_events');
        Schema::drop('referral_rewards');
        Schema::drop('referrals');

        app(ReferralHooks::class)->purchaseChanged($purchase->user_id, $purchase->id, 'refund');

        Exceptions::assertReportedCount(1);
    }

    public function test_a_broken_hook_never_breaks_the_settlement_or_the_refund(): void
    {
        $referral = $this->referral();
        $order = $this->paid($referral->referred, 50000, ['status' => CoinPurchase::CREATED, 'provider_payment_id' => null, 'paid_at' => null]);
        $this->app->bind(Dispatcher::class, fn () => throw new RuntimeException('bus down'));
        Exceptions::fake();

        $settled = app(CoinPurchaseService::class)->settle($order, 'pay_HOOK1');
        $this->assertSame(CoinPurchase::PAID, $settled->status);
        $this->assertSame(0, ReferralReward::query()->count(), 'the evaluation could not be queued; the sweep picks it up');

        $this->assertSame('refunded', app(RefundSettlementService::class)->applyProcessedRefund($settled->fresh(), 'rfnd_H1', 50000));
        $this->assertSame(CoinPurchase::REFUNDED, $order->fresh()->status);
        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'bus down');
    }

    public function test_the_sweep_recovers_an_evaluation_the_hook_could_not_queue(): void
    {
        $referral = $this->referral();
        $this->paid($referral->referred, 50000);

        $this->artisan('referrals:reconcile')->assertExitCode(0);

        $this->assertSame(ReferralReward::PENDING_REVIEW, $this->reward($referral)->status);
    }

    public function test_the_job_is_unique_until_processing_and_evaluates(): void
    {
        $job = new EvaluateReferral(7, 'settled');

        $this->assertInstanceOf(ShouldBeUniqueUntilProcessing::class, $job);
        $this->assertSame('7', $job->uniqueId());
        $this->assertSame(300, $job->uniqueFor);
        $this->assertSame(5, $job->tries);
        $this->assertSame([10, 60, 300, 900], $job->backoff());

        $referral = $this->referral();
        $this->paid($referral->referred, 50000);
        (new EvaluateReferral($referral->id, 'settled'))->handle(app(ReferralRewardService::class));
        $this->assertSame(ReferralReward::PENDING_REVIEW, $this->reward($referral)->status);
    }

    public function test_the_job_releases_itself_when_the_payment_mode_is_not_known_yet(): void
    {
        $referral = $this->referral();
        config(['services.razorpay.mode' => 'broken']);
        $queueJob = \Mockery::mock(Job::class);
        $queueJob->shouldReceive('release')->once()->with(300);
        $job = new EvaluateReferral($referral->id);
        $job->setJob($queueJob);

        $job->handle(app(ReferralRewardService::class));
    }

    public function test_the_signal_job_collects_then_re_evaluates_the_referral(): void
    {
        $referral = $this->referral();
        $purchase = $this->paid($referral->referred, 50000, ['provider_payment_id' => 'pay_SIGJOB']);
        $this->fakeGateway(['api.razorpay.com/v1/payments/pay_SIGJOB' => Http::response(['id' => 'pay_SIGJOB', 'vpa' => 'friend@upi'])]);

        (new CollectPaymentRiskSignals($purchase->id))->handle(app(PaymentRiskSignalCollector::class));

        $this->assertSame(1, UserRiskSignal::query()->where('kind', 'pay_vpa')->count());
        $this->assertSame(ReferralReward::PENDING_REVIEW, $this->reward($referral)->status);
    }
}
