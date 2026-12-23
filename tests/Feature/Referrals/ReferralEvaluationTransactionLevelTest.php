<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Models\ReferralReward;
use App\Services\Referrals\ReferralHooks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Referrals\Concerns\ReferralFixtures;
use Tests\TestCase;

/**
 * With a synchronous queue a dispatched job runs at the dispatch site. The hooks must therefore wait for the outermost
 * commit, so ReferralRewardService::evaluate() (which defers when a transaction is open outside unit tests) never sees
 * the caller's transaction. RefreshDatabase wraps each test in one transaction, so levels are compared to a baseline.
 */
final class ReferralEvaluationTransactionLevelTest extends TestCase
{
    use ReferralFixtures;
    use RefreshDatabase;

    /** @var list<int> transaction level at every referral lookup by id (the first is evaluate()'s own entry lookup, later ones run in its own transaction) */
    private array $levels = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReferrals();
        config(['queue.default' => 'sync']);
        DB::listen(function ($query): void {
            if (preg_match('/from [`"]referrals[`"] where [`"]referrals[`"]\.[`"]id[`"] = \?/', $query->sql) === 1) {
                $this->levels[] = DB::transactionLevel();
            }
        });
    }

    public function test_sync_queue_evaluation_after_a_settlement_hook_runs_outside_the_callers_transaction(): void
    {
        $referral = $this->referral();
        $purchase = $this->paid($referral->referred, 50000, ['provider_payment_id' => 'pay_LVL1']);
        Http::fake(['*' => Http::response(['id' => 'pay_LVL1', 'vpa' => 'friend@upi'])]);
        $base = DB::transactionLevel();
        $this->levels = [];
        $during = null;

        DB::transaction(function () use ($purchase, &$during): void {
            app(ReferralHooks::class)->purchaseChanged($purchase->user_id, $purchase->id, 'settled');
            $during = $this->levels;
        });

        $this->assertSame([], $during, 'evaluate() ran inside the caller transaction');
        $this->assertNotEmpty($this->levels, 'evaluation never ran');
        $this->assertSame($base, $this->levels[0], 'evaluate() started inside a transaction opened by the caller');
        $this->assertSame(ReferralReward::PENDING_REVIEW, $this->reward($referral)->status);
    }

    public function test_sync_queue_evaluation_after_a_refund_hook_runs_outside_a_nested_caller_transaction(): void
    {
        $referral = $this->referral();
        $purchase = $this->paid($referral->referred, 1000);
        $base = DB::transactionLevel();
        $this->levels = [];
        $during = null;

        DB::transaction(function () use ($purchase, &$during): void {
            DB::transaction(function () use ($purchase): void {
                app(ReferralHooks::class)->purchaseChanged($purchase->user_id, $purchase->id, 'refund');
            });
            $during = $this->levels;
        });

        $this->assertSame([], $during, 'evaluate() ran before the outermost commit');
        $this->assertNotEmpty($this->levels, 'evaluation never ran');
        $this->assertSame($base, $this->levels[0], 'evaluate() started inside a transaction opened by the caller');
    }
}
