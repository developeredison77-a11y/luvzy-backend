<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\CallGift;
use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\Gift;
use App\Models\HostPayoutAccount;
use App\Models\Referral;
use App\Models\ReferralCode;
use App\Models\ReferralEarningHold;
use App\Models\ReferralEvent;
use App\Models\ReferralReward;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Models\WithdrawalRequest;
use App\Models\WithdrawalStatusHistory;
use App\Services\Admin\WithdrawalReviewService;
use App\Services\HostWithdrawalService;
use App\Services\Payments\RazorpayWebhookProcessor;
use App\Services\Referrals\ReferralEarningsHoldService;
use App\Services\Referrals\ReferralRewardService;
use App\Services\Wallet\HostEarningsCreditService;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\FinancialMySqlHarness;
use Tests\Feature\Concerns\FinancialMySqlLedger;
use Tests\TestCase;

/**
 * Referral-funded host earnings holds under real MySQL concurrency (separate PHP processes, Http::fake instead of Razorpay).
 * Run only against an explicitly provisioned, migrated, synthetic local MySQL database (see FinancialMySqlHarness). The
 * database is never reset: every test creates fresh people and asserts per-entity results.
 *
 * Standard scenario (own_coins_first_v1): the referrer starts with 300 coins, the reward adds 500 (800). Six call-minute
 * spends of 100 coins each follow, every one paying a host. After the sixth the balance is 200, so reward coins were spent
 * from the fourth minute on (D4, D5, D6 consume 100 each: T = 300). A refund then reverses the reward: the debit is
 * min(500, 200) = 200, the shortfall S = 300 and holds = earning x consumed x min(S, T) / (debit units x T) = the whole
 * earning of D4, D5 and D6. D1..D3 stay free.
 *
 * Lock order under test: coin wallet, host earnings wallets ascending, hold rows; a hold is inserted only while the host's
 * earnings wallet is locked, and withdrawals / approvals read the held sum under that wallet lock.
 */
final class FinancialMySqlReferralEarningHoldRaceTest extends TestCase
{
    use FinancialMySqlContention;
    use FinancialMySqlHarness;
    use FinancialMySqlLedger;

    private const EARNING = 20000;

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

    protected function tearDown(): void
    {
        $this->tearDownFinancialMySqlContention();
        parent::tearDown();
    }

    /** @return array<string, array{0: list<int>}> release stage per worker [first worker, reversal]: who reaches the wallet lock queue first */
    public static function arrivalOrders(): array
    {
        return ['request or approval queues first' => [[0, 1]], 'reversal queues first' => [[1, 0]]];
    }

    // ---- R1: reversal racing a withdrawal request ------------------------------------------------------------------------

    /** Host balance 120000, 60000 of it becomes held. A 100000 request is either refused (hold first) or reserved but then never approvable. */
    public function test_r1_reversal_racing_a_withdrawal_request_never_lets_held_earnings_be_requested_and_approved(): void
    {
        foreach (range(1, 3) as $round) {
            [$host, $payout] = $this->hostWithPayout();
            $scenario = $this->scenario(array_fill(0, 6, $host), array_fill(0, 6, self::EARNING));
            $this->assertSame(6 * self::EARNING, $this->balanceOf($host, 'earnings'));
            $this->refund($scenario['purchase']);

            $results = $this->race([
                ['withdraw-create', ['host_id' => $host->id, 'amount' => '1000.00', 'payout_account_id' => $payout->id, 'key' => $this->key()]],
                ['referral-evaluate', ['referral_id' => $scenario['referral']->id]],
            ]);

            $this->assertSame('ok:reversed', $results[1], 'round '.$round.' '.json_encode($results));
            $this->assertSettledRequestVersusHold($host, $scenario['reward'], $results[0], 1000_00, 'round '.$round);
        }
    }

    /**
     * Deterministic arrival order on the host earnings wallet lock (held by the coordinator while both workers queue behind it):
     * the request queues first, or the reversal queues first. The queue order decides who commits first; the end state must be
     * the matching one, and neither side may deadlock or time out.
     */
    #[DataProvider('arrivalOrders')]
    public function test_r1_request_and_reversal_queued_on_the_host_wallet_lock_end_consistently(array $stageOf): void
    {
        [$host, $payout] = $this->hostWithPayout();
        $scenario = $this->scenario(array_fill(0, 6, $host), array_fill(0, 6, self::EARNING));
        $this->refund($scenario['purchase']);

        $run = $this->launch([
            ['withdraw-create', ['host_id' => $host->id, 'amount' => '1000.00', 'payout_account_id' => $payout->id, 'key' => $this->key()]],
            ['referral-evaluate', ['referral_id' => $scenario['referral']->id]],
        ], $stageOf, 'r1-request-vs-reversal');
        $out = $this->contendOnHostWallet($run, $host);

        $this->assertSame('ok:reversed', $out['results'][1], json_encode($out['results']));
        $requestFirst = $stageOf[0] < $stageOf[1];
        if ($requestFirst) {
            $this->assertMatchesRegularExpression('/\Aok:\d+\z/', $out['results'][0], json_encode($out['results']));
        } else {
            $this->assertSame('validation:amount', $out['results'][0], 'The hold was committed first: only 60000 is requestable. '.json_encode($out['results']));
        }
        $this->assertSettledRequestVersusHold($host, $scenario['reward'], $out['results'][0], 1000_00, 'order '.json_encode($stageOf));
    }
    // ---- R2: two concurrent evaluations -----------------------------------------------------------------------------------

    public function test_r2_two_concurrent_evaluations_create_each_hold_once_with_one_held_event(): void
    {
        foreach (range(1, 3) as $round) {
            $hosts = [$this->host(), $this->host(), $this->host()];
            $scenario = $this->scenario([$hosts[0], $hosts[1], $hosts[2], $hosts[0], $hosts[1], $hosts[2]], array_fill(0, 6, self::EARNING));
            $this->refund($scenario['purchase']);
            $reward = $scenario['reward'];

            $results = $this->race([
                ['referral-evaluate', ['referral_id' => $scenario['referral']->id]],
                ['referral-evaluate', ['referral_id' => $scenario['referral']->id]],
            ]);

            sort($results);
            $this->assertSame(['ok:reversed', 'ok:unchanged'], $results, 'round '.$round);
            $holds = ReferralEarningHold::query()->where('referral_reward_id', $reward->id)->get();
            $this->assertCount(3, $holds, 'D4, D5 and D6 are held exactly once.');
            $this->assertSame(3, $holds->pluck('earning_ledger_entry_id')->unique()->count());
            $this->assertSame([ReferralEarningHold::BASIS_REVERSAL], $holds->pluck('basis')->unique()->values()->all());
            $this->assertSame(3 * self::EARNING, (int) $holds->sum('held_paise'));
            $this->assertSame(1, ReferralEvent::query()->where('referral_reward_id', $reward->id)->where('type', ReferralEvent::EARNINGS_HELD)->count());
            $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'referral-reward:'.$reward->id.':reversal')->count());
            $reward = $reward->fresh();
            $this->assertSame(200, (int) $reward->reversed_units);
            $this->assertSame(300, (int) $reward->reversal_shortfall);
            $this->assertSame(0, $this->balanceOf($scenario['referrer']));
            $this->assertSame(ReferralRewardService::UNCHANGED, app(ReferralRewardService::class)->evaluate($scenario['referral']->id, 'sweep'));
            $this->assertSame(3, ReferralEarningHold::query()->where('referral_reward_id', $reward->id)->count());
            $this->assertSame(1, ReferralEvent::query()->where('referral_reward_id', $reward->id)->where('type', ReferralEvent::EARNINGS_HELD)->count());
        }
    }

    // ---- R3: admin resolve racing a reversal --------------------------------------------------------------------------------

    public function test_r3_admin_resolve_racing_a_reversal_leaves_no_active_pending_rows_and_no_duplicates(): void
    {
        foreach (range(1, 4) as $round) {
            $host = $this->host();
            $scenario = $this->scenario(array_fill(0, 6, $host), array_fill(0, 6, self::EARNING), dispute: true);
            $reward = $scenario['reward'];
            $this->assertSame(3, $this->holdsOf($reward, ReferralEarningHold::BASIS_DISPUTE_PENDING)->where('status', ReferralEarningHold::ACTIVE)->count(), 'The pending dispute holds D4..D6.');
            $this->assertSame(ReferralReward::CASE_OPEN, $reward->fresh()->case_status);
            $this->refund($scenario['purchase']);
            $admin = $this->admin('super-admin');

            $results = $this->race([
                ['referral-resolve', ['reward_id' => $reward->id, 'admin_id' => $admin->id]],
                ['referral-evaluate', ['referral_id' => $scenario['referral']->id]],
            ]);

            $this->assertSame('ok', $results[0], 'round '.$round.' '.json_encode($results));
            $this->assertSame('ok:reversed', $results[1], 'round '.$round.' '.json_encode($results));
            $reward = $reward->fresh();
            $all = $this->holdsOf($reward);
            $this->assertSame(0, $all->where('basis', ReferralEarningHold::BASIS_DISPUTE_PENDING)->where('status', ReferralEarningHold::ACTIVE)->count(), 'No active pending row survives.');
            $this->assertSame(3, $all->where('basis', ReferralEarningHold::BASIS_DISPUTE_PENDING)->count());
            $this->assertSame(3, $all->where('basis', ReferralEarningHold::BASIS_REVERSAL)->count());
            $this->assertSame(6, $all->count());
            $this->assertSame($all->count(), $all->map(fn (ReferralEarningHold $hold): string => $hold->earning_ledger_entry_id.'|'.$hold->basis)->unique()->count(), 'No duplicate (earning, basis).');
            $this->assertSame(ReferralReward::REVERSED, $reward->status);

            $active = $all->where('status', ReferralEarningHold::ACTIVE);
            if ($reward->case_status === ReferralReward::CASE_RESOLVED) {
                // Reversal first, then the resolve released everything it could see.
                $this->assertCount(0, $active, 'A resolved case never keeps an active hold.');
                $this->assertCount(3, $all->where('basis', ReferralEarningHold::BASIS_REVERSAL)->where('release_reason', ReferralEarningHold::REASON_CASE_RESOLVED));
            } else {
                // Resolve first (released the pending holds), the reversal then reopened the case and held D4..D6 again.
                $this->assertSame(ReferralReward::CASE_OPEN, $reward->case_status);
                $this->assertSame(ReferralReward::CASE_REASON_REVERSAL, $reward->case_reason);
                $this->assertCount(3, $active);
                $this->assertSame([ReferralEarningHold::BASIS_REVERSAL], $active->pluck('basis')->unique()->values()->all());
                $this->assertSame(3 * self::EARNING, (int) $active->sum('held_paise'));
            }
            $this->assertSame(2, ReferralEvent::query()->where('referral_reward_id', $reward->id)->where('type', ReferralEvent::EARNINGS_HELD)->count());
        }
    }

    // ---- R4: two concurrent resolves -----------------------------------------------------------------------------------------

    public function test_r4_two_concurrent_resolves_release_the_holds_once(): void
    {
        foreach (range(1, 3) as $round) {
            $host = $this->host();
            $scenario = $this->scenario(array_fill(0, 6, $host), array_fill(0, 6, self::EARNING));
            $this->refund($scenario['purchase']);
            $this->assertSame(ReferralRewardService::REVERSED, $this->evaluateHere($scenario['referral']));
            $reward = $scenario['reward']->fresh();
            $this->assertSame(3, $this->holdsOf($reward)->where('status', ReferralEarningHold::ACTIVE)->count());
            $first = $this->admin('super-admin');
            $second = $this->admin('super-admin');

            $results = $this->race([
                ['referral-resolve', ['reward_id' => $reward->id, 'admin_id' => $first->id]],
                ['referral-resolve', ['reward_id' => $reward->id, 'admin_id' => $second->id]],
            ]);

            sort($results);
            $this->assertSame(['ok', 'rejected:no_open_case'], $results, 'round '.$round);
            $holds = $this->holdsOf($reward);
            $this->assertCount(3, $holds);
            $this->assertCount(0, $holds->where('status', ReferralEarningHold::ACTIVE));
            $this->assertSame([ReferralEarningHold::REASON_CASE_RESOLVED], $holds->pluck('release_reason')->unique()->values()->all());
            $this->assertCount(1, $holds->pluck('released_by_admin_id')->unique(), 'One admin released them all.');
            $this->assertContains((int) $holds->first()->released_by_admin_id, [$first->id, $second->id]);
            $this->assertSame(1, ReferralEvent::query()->where('referral_reward_id', $reward->id)->where('type', ReferralEvent::EARNINGS_RELEASED)->count());
            $this->assertSame(1, ReferralEvent::query()->where('referral_reward_id', $reward->id)->where('type', ReferralEvent::CASE_RESOLVED)->count());
            $released = ReferralEvent::query()->where('referral_reward_id', $reward->id)->where('type', ReferralEvent::EARNINGS_RELEASED)->sole();
            $this->assertSame(3 * self::EARNING, (int) $released->data['total']);
            $this->assertSame(ReferralReward::CASE_RESOLVED, $reward->fresh()->case_status);
        }
    }

    // ---- R5: approval racing hold creation -----------------------------------------------------------------------------------

    /**
     * Request 100000 first (balance 120000 -> 20000), then the approval races the reversal that holds 60000. The approval is
     * either serialized before the hold (allowed: nothing was held yet, the hold then shows as uncovered) or sees it and is refused.
     */
    public function test_r5_approval_racing_hold_creation_never_approves_held_earnings(): void
    {
        foreach (range(1, 4) as $round) {
            [$host, $payout] = $this->hostWithPayout();
            $scenario = $this->scenario(array_fill(0, 6, $host), array_fill(0, 6, self::EARNING));
            $withdrawal = app(HostWithdrawalService::class)->create($host, '1000.00', $payout->id, $this->key());
            $this->assertSame(20000, $this->balanceOf($host, 'earnings'));
            $this->refund($scenario['purchase']);
            $admin = $this->admin('finance-manager');

            $results = $this->race([
                ['withdraw-review', ['withdrawal_id' => $withdrawal->id, 'admin_id' => $admin->id, 'to' => 'approved', 'reason' => 'Race approve', 'acknowledge_funding_risk' => true]],
                ['referral-evaluate', ['referral_id' => $scenario['referral']->id]],
            ]);

            $this->assertSame('ok:reversed', $results[1], 'round '.$round.' '.json_encode($results));
            $this->assertApprovalOutcome($withdrawal, $scenario['reward'], $results[0], 'round '.$round);
        }
    }

    /** Deterministic arrival order on the host earnings wallet lock: approval first (allowed, hold lands after) or hold first (approval refused). */
    #[DataProvider('arrivalOrders')]
    public function test_r5_approval_and_hold_creation_queued_on_the_host_wallet_lock_end_consistently(array $stageOf): void
    {
        [$host, $payout] = $this->hostWithPayout();
        $scenario = $this->scenario(array_fill(0, 6, $host), array_fill(0, 6, self::EARNING));
        $withdrawal = app(HostWithdrawalService::class)->create($host, '1000.00', $payout->id, $this->key());
        $this->refund($scenario['purchase']);
        $admin = $this->admin('finance-manager');

        $run = $this->launch([
            ['withdraw-review', ['withdrawal_id' => $withdrawal->id, 'admin_id' => $admin->id, 'to' => 'approved', 'reason' => 'Race approve', 'acknowledge_funding_risk' => true]],
            ['referral-evaluate', ['referral_id' => $scenario['referral']->id]],
        ], $stageOf, 'r5-approval-vs-hold');
        $out = $this->contendOnHostWallet($run, $host);

        $this->assertSame('ok:reversed', $out['results'][1], json_encode($out['results']));
        $approvalFirst = $stageOf[0] < $stageOf[1];
        $this->assertSame($approvalFirst ? 'ok' : 'validation:status', $out['results'][0], json_encode($out['results']));
        $this->assertApprovalOutcome($withdrawal, $scenario['reward'], $out['results'][0], 'order '.json_encode($stageOf));
    }
    // ---- R6: a gift racing the reversal ----------------------------------------------------------------------------------------

    /**
     * Referrer 300 coins + reward 500; a Spotlight debit of 500 (absorbs taint, pays no host), call minute 1 (40 coins, host 240 paise)
     * leave 260. A 100-coin gift (host 600 paise) races the reversal. Gift first: S = T = 340, minute and gift both held. Reversal
     * first: the gift is refused (balance 0), S = T = 240, only the minute is held. Either way the holds equal attribute() at the bound.
     */
    public function test_r6_gift_racing_a_reversal_holds_exactly_what_attribute_recomputes_up_to_the_bound(): void
    {
        $sawGift = false;
        $sawRefusal = false;
        foreach (range(1, 6) as $round) {
            $plan = $this->plan(videoRate: 40, commission: '30.00');
            $referrer = $this->boy(300);
            $friend = $this->boy();
            $referral = $this->referralFor($referrer, $friend);
            $purchase = $this->settle($this->purchase($friend, 50000));
            $this->evaluateAndApproveHere($referral);
            $reward = ReferralReward::query()->where('referral_id', $referral->id)->sole();
            $wallets = app(MemberWalletService::class);
            $wallets->debit($wallets->coinWallet($referrer->id), 500, 'race-spot-'.bin2hex(random_bytes(6)), 'spotlight_booking', '1', 'Spotlight');
            $host = $this->girl($plan->id);
            $call = $this->ongoingCall($referrer, $host, 5, 1);
            $gift = Gift::query()->create(['code' => 'fin-'.bin2hex(random_bytes(6)), 'name' => 'Race gift', 'coin_price' => 100, 'is_active' => true, 'display_order' => 999]);
            $this->assertSame(260, $this->balanceOf($referrer));
            $this->refund($purchase);

            $results = $this->race([
                ['gift-send', ['call_id' => $call->id, 'sender_id' => $referrer->id, 'gift_id' => $gift->id, 'key' => $this->key()]],
                ['referral-evaluate', ['referral_id' => $referral->id]],
            ]);

            $this->assertSame('ok:reversed', $results[1], 'round '.$round.' '.json_encode($results));
            $giftSent = str_starts_with($results[0], 'ok:');
            $this->assertTrue($giftSent || $results[0] === 'call-exception:422:gift_not_enough_coins', 'round '.$round.' '.json_encode($results));
            $sawGift = $sawGift || $giftSent;
            $sawRefusal = $sawRefusal || ! $giftSent;
            $reward = $reward->fresh();
            $this->assertSame(ReferralReward::REVERSED, $reward->status);
            $expectedS = $giftSent ? 340 : 240;
            $this->assertSame($expectedS, (int) $reward->reversal_shortfall, 'round '.$round.' '.json_encode($results));
            $this->assertSame($giftSent ? 160 : 260, (int) $reward->reversed_units);
            $this->assertSame(0, $this->balanceOf($referrer));

            $holds = $this->holdsOf($reward);
            $this->assertHoldsEqualAttribution($reward, $holds);
            $rows = $holds->keyBy('earning_ledger_entry_id');
            $minuteEarning = WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:1:earning")->sole();
            $this->assertSame($this->expectedHostPaise(), (int) $rows->get($minuteEarning->id)?->held_paise, 'The minute earning is held in full.');
            if ($giftSent) {
                $giftRow = CallGift::query()->where('call_session_id', $call->id)->sole();
                $this->assertSame((int) $giftRow->earning_ledger_entry_id, (int) $rows->get($giftRow->earning_ledger_entry_id)?->earning_ledger_entry_id, 'The gift earning is held.');
                $this->assertSame((int) $giftRow->host_paise, (int) $rows->get($giftRow->earning_ledger_entry_id)->held_paise);
                $this->assertCount(2, $holds);
            } else {
                $this->assertSame(0, CallGift::query()->where('call_session_id', $call->id)->count());
                $this->assertCount(1, $holds, 'A refused gift is never held.');
            }
            // Never more than the reversal shortfall at the host's coin share (6 paise per coin at plan 30% and 0.2 INR per coin).
            $this->assertLessThanOrEqual($expectedS * 6, (int) $holds->sum('held_paise'));
            $this->assertSame(1, ReferralEvent::query()->where('referral_reward_id', $reward->id)->where('type', ReferralEvent::EARNINGS_HELD)->count());
        }
        $this->assertTrue($sawGift || $sawRefusal);
    }

    /**
     * Deterministic gift-first order on the referrer's coin wallet: the gift queues first and commits first, the evaluation (whose
     * transaction snapshot was taken before it waited for the wallet) then reverses. The gift's host earning must still be held.
     */
    public function test_r6_gift_committed_while_the_reversal_waits_for_the_coin_wallet_is_still_held(): void
    {
        $plan = $this->plan(videoRate: 40, commission: '30.00');
        $referrer = $this->boy(300);
        $friend = $this->boy();
        $referral = $this->referralFor($referrer, $friend);
        $purchase = $this->settle($this->purchase($friend, 50000));
        $this->evaluateAndApproveHere($referral);
        $reward = ReferralReward::query()->where('referral_id', $referral->id)->sole();
        $wallets = app(MemberWalletService::class);
        $wallets->debit($wallets->coinWallet($referrer->id), 500, 'race-spot-'.bin2hex(random_bytes(6)), 'spotlight_booking', '1', 'Spotlight');
        $host = $this->girl($plan->id);
        $call = $this->ongoingCall($referrer, $host, 5, 1);
        $gift = Gift::query()->create(['code' => 'fin-'.bin2hex(random_bytes(6)), 'name' => 'Race gift', 'coin_price' => 100, 'is_active' => true, 'display_order' => 999]);
        $this->refund($purchase);

        $run = $this->launch([
            ['gift-send', ['call_id' => $call->id, 'sender_id' => $referrer->id, 'gift_id' => $gift->id, 'key' => $this->key()]],
            ['referral-evaluate', ['referral_id' => $referral->id]],
        ], [0, 1], 'r6-gift-first');
        $out = $this->contendOnHostWallet($run, $referrer, 'coins');

        $this->assertMatchesRegularExpression('/\Aok:\d+\z/', $out['results'][0], json_encode($out['results']));
        $this->assertSame('ok:reversed', $out['results'][1], json_encode($out['results']));
        $reward = $reward->fresh();
        $this->assertSame(340, (int) $reward->reversal_shortfall);
        $holds = $this->holdsOf($reward);
        $this->assertHoldsEqualAttribution($reward, $holds);
        $giftRow = CallGift::query()->where('call_session_id', $call->id)->sole();
        $this->assertSame((int) $giftRow->host_paise, (int) $holds->firstWhere('earning_ledger_entry_id', $giftRow->earning_ledger_entry_id)?->held_paise, 'The gift that committed before the reversal bound must be held.');
    }

    // ---- R7: multi-host hold creation plus three host withdrawals ----------------------------------------------------------------

    public function test_r7_multi_host_hold_creation_and_three_host_withdrawals_finish_without_deadlock(): void
    {
        foreach (range(1, 4) as $round) {
            $hosts = [];
            $payouts = [];
            for ($i = 0; $i < 3; $i++) {
                [$hosts[$i], $payouts[$i]] = $this->hostWithPayout();
            }
            $scenario = $this->scenario([$hosts[0], $hosts[1], $hosts[2], $hosts[0], $hosts[1], $hosts[2]], array_fill(0, 6, 30000));
            foreach ($hosts as $host) {
                // Unrelated earnings keep 50000 withdrawable whatever order the processes run in.
                app(HostEarningsCreditService::class)->credit($host, 100000, $this->key(), 'call_minute_earning', $this->key(), 'Unrelated');
                $this->assertSame(160000, $this->balanceOf($host, 'earnings'));
            }
            $this->refund($scenario['purchase']);

            $workers = [];
            foreach ($hosts as $i => $host) {
                $workers[] = ['withdraw-create', ['host_id' => $host->id, 'amount' => '500.00', 'payout_account_id' => $payouts[$i]->id, 'key' => $this->key()]];
            }
            $workers[] = ['referral-evaluate', ['referral_id' => $scenario['referral']->id]];

            $results = $this->race($workers);

            $this->assertSame('ok:reversed', $results[3], 'round '.$round.' '.json_encode($results));
            foreach (range(0, 2) as $i) {
                $this->assertMatchesRegularExpression('/\Aok:\d+\z/', $results[$i], 'round '.$round.' host '.$i.' '.json_encode($results));
                $this->assertSame(110000, $this->balanceOf($hosts[$i], 'earnings'));
                $this->assertSame(1, WithdrawalRequest::query()->where('user_id', $hosts[$i]->id)->count());
            }
            $holds = $this->holdsOf($scenario['reward']);
            $this->assertCount(3, $holds);
            $this->assertSame(3 * 30000, (int) $holds->sum('held_paise'));
            $this->assertSame(3, $holds->pluck('host_user_id')->unique()->count());
            $this->assertSame(1, ReferralEvent::query()->where('referral_reward_id', $scenario['reward']->id)->where('type', ReferralEvent::EARNINGS_HELD)->count());
        }
    }

    /**
     * Worst-case interleaving: the reversal already locked the earnings wallets of hosts 1 and 2 (ascending) and waits for host 3's
     * (held by the coordinator) when the three hosts' withdrawal requests arrive. Releasing host 3 must let everything finish.
     */
    public function test_r7_reversal_holding_two_host_wallets_while_three_withdrawals_arrive_finishes_without_deadlock(): void
    {
        $hosts = [];
        $payouts = [];
        for ($i = 0; $i < 3; $i++) {
            [$hosts[$i], $payouts[$i]] = $this->hostWithPayout();
        }
        $scenario = $this->scenario([$hosts[0], $hosts[1], $hosts[2], $hosts[0], $hosts[1], $hosts[2]], array_fill(0, 6, 30000));
        foreach ($hosts as $host) {
            app(HostEarningsCreditService::class)->credit($host, 100000, $this->key(), 'call_minute_earning', $this->key(), 'Unrelated');
        }
        $this->refund($scenario['purchase']);
        $workers = [['referral-evaluate', ['referral_id' => $scenario['referral']->id]]];
        foreach ($hosts as $i => $host) {
            $workers[] = ['withdraw-create', ['host_id' => $host->id, 'amount' => '500.00', 'payout_account_id' => $payouts[$i]->id, 'key' => $this->key()]];
        }

        $run = $this->launch($workers, [0, 1, 1, 1], 'r7-reversal-vs-three-withdrawals');
        $out = $this->contendOnHostWallet($run, $hosts[2]);

        $this->assertSame('ok:reversed', $out['results'][0], json_encode($out['results']));
        foreach ([1, 2, 3] as $index) {
            $this->assertMatchesRegularExpression('/\Aok:\d+\z/', $out['results'][$index], 'host '.($index - 1).' '.json_encode($out['results']));
        }
        $holds = $this->holdsOf($scenario['reward']);
        $this->assertCount(3, $holds);
        $this->assertSame(3 * 30000, (int) $holds->sum('held_paise'));
        foreach ($hosts as $host) {
            $this->assertSame(1, WithdrawalRequest::query()->where('user_id', $host->id)->count());
        }
    }

    // ---- assertions ----------------------------------------------------------------------------------------------------------------

    /** After a request raced the reversal: the 60000 hold exists; a reserved request is never approvable over it; a refused one reserved nothing. */
    private function assertSettledRequestVersusHold(User $host, ReferralReward $reward, string $createResult, int $requestedPaise, string $context): void
    {
        $this->assertSame(3 * self::EARNING, (int) $this->holdsOf($reward)->where('status', ReferralEarningHold::ACTIVE)->sum('held_paise'), $context);
        $this->assertHoldsEqualAttribution($reward->fresh(), $this->holdsOf($reward));
        $requests = WithdrawalRequest::query()->where('user_id', $host->id)->get();
        if (str_starts_with($createResult, 'ok:')) {
            $this->assertCount(1, $requests, $context);
            $this->assertSame((int) substr($createResult, 3), (int) $requests->first()->id);
            $this->assertSame($requestedPaise, (int) $requests->first()->amount_minor);
            $this->assertSame(6 * self::EARNING - $requestedPaise, $this->balanceOf($host, 'earnings'), $context);
            // Requested before the hold existed: it is reserved, but 60000 is held against a remaining 20000, so approval must refuse.
            $this->assertApprovalRefusedByHold($requests->first(), $context);
            $this->assertSame('pending', $requests->first()->fresh()->status);
        } else {
            $this->assertSame('validation:amount', $createResult, $context);
            $this->assertCount(0, $requests, $context);
            $this->assertSame(6 * self::EARNING, $this->balanceOf($host, 'earnings'), 'A refused request reserves nothing.');
        }
    }

    /** The racing approval was either serialized before the hold, or saw it and refused. Never approved over a visible hold. */
    private function assertApprovalOutcome(WithdrawalRequest $withdrawal, ReferralReward $reward, string $approveResult, string $context): void
    {
        $this->assertContains($approveResult, ['ok', 'validation:status'], $context.' (deadlock or lock timeout is a failure): '.$approveResult);
        $holds = $this->holdsOf($reward);
        $this->assertSame(3 * self::EARNING, (int) $holds->where('status', ReferralEarningHold::ACTIVE)->sum('held_paise'), $context);
        $this->assertHoldsEqualAttribution($reward->fresh(), $holds);
        $withdrawal = $withdrawal->fresh();
        if ($approveResult === 'ok') {
            $this->assertSame('approved', $withdrawal->status, $context);
            $history = WithdrawalStatusHistory::query()->where('withdrawal_request_id', $withdrawal->id)->where('to_status', 'approved')->sole();
            // Serialized before the hold: the approval committed first, so no hold row can be older than it.
            foreach ($holds as $hold) {
                $this->assertGreaterThanOrEqual($history->created_at->getTimestamp(), $hold->created_at->getTimestamp(), $context.': a hold older than the approval means the approval ignored it.');
            }
            $audit = AdminAuditLog::query()->where('action', 'withdrawals.approved')->where('subject_id', (string) $withdrawal->id)->latest('id')->firstOrFail();
            $this->assertSame(0, (int) $audit->after_values['referral_blocking_paise'], $context.': an approval is only audited with nothing blocking.');
        } else {
            $this->assertSame('pending', $withdrawal->status, $context);
            $this->assertApprovalRefusedByHold($withdrawal, $context);
        }
    }

    private function assertApprovalRefusedByHold(WithdrawalRequest $withdrawal, string $context): void
    {
        $admin = $this->admin('finance-manager')->fresh();
        try {
            app(WithdrawalReviewService::class)->transition(Request::create('/admin/withdrawals/x', 'PATCH'), $admin, $withdrawal, 'approved', 'Check hold', null, true);
            $this->fail($context.': approval went through while the host earnings are held for a referral case.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('held for referral case', implode(' ', $exception->errors()['status'] ?? []), $context);
        }
    }

    /** Reversal holds equal the pure attribution recomputed at the bound (shortfall capped at the consumed total), nothing more. */
    private function assertHoldsEqualAttribution(ReferralReward $reward, Collection $holds): void
    {
        $this->assertSame(ReferralReward::REVERSED, $reward->status);
        $bound = $reward->reversal_ledger_entry_id !== null
            ? (int) $reward->reversal_ledger_entry_id - 1
            : (int) WalletLedgerEntry::query()->where('wallet_account_id', $this->walletId(User::query()->findOrFail($reward->referrer_user_id)))->max('id');
        $attribution = app(ReferralEarningsHoldService::class)->attribute($reward, $bound);
        $total = $attribution['consumed'];
        $capped = min((int) $reward->reversal_shortfall, $total);
        $expected = [];
        foreach ($attribution['spends'] as $spend) {
            $held = $total > 0 ? intdiv($spend['earning_paise'] * $spend['consumed'] * $capped, $spend['debit_units'] * $total) : 0;
            if ($held > 0) {
                $expected[$spend['earning_id']] = $held;
            }
        }
        $actual = $holds->where('basis', ReferralEarningHold::BASIS_REVERSAL)->mapWithKeys(fn (ReferralEarningHold $hold): array => [(int) $hold->earning_ledger_entry_id => (int) $hold->held_paise])->all();
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual, 'Holds must equal attribute() recomputed at the reversal bound.');
    }

    // ---- fixtures -----------------------------------------------------------------------------------------------------------------

    /**
     * Referrer with 300 coins, a friend with a Rs 500 purchase, the 500-coin reward credited (balance 800), then six
     * 100-coin call-minute spends paying $hosts[i] $paise[i] each. With $dispute the purchase has an open chargeback and the
     * evaluation opens the case and writes the pending holds.
     *
     * @param  list<User>  $hosts
     * @param  list<int>  $paise
     * @return array{referrer: User, friend: User, referral: Referral, purchase: CoinPurchase, reward: ReferralReward}
     */
    private function scenario(array $hosts, array $paise, bool $dispute = false): array
    {
        $referrer = $this->boy(300);
        $friend = $this->boy();
        $referral = $this->referralFor($referrer, $friend);
        $purchase = $this->settle($this->purchase($friend, 50000));
        $this->evaluateAndApproveHere($referral);
        $this->assertSame(800, $this->balanceOf($referrer));
        $wallets = app(MemberWalletService::class);
        $callId = random_int(10_000_000, 900_000_000);
        foreach (range(1, 6) as $minute) {
            $key = "call:{$callId}:minute:{$minute}";
            $wallets->debit($wallets->coinWallet($referrer->id), 100, $key, 'call_minute', (string) $callId, 'Race minute');
            app(HostEarningsCreditService::class)->credit($hosts[$minute - 1], $paise[$minute - 1], $key.':earning', 'call_minute_earning', (string) $callId, 'Race share');
        }
        $this->assertSame(200, $this->balanceOf($referrer));
        $reward = ReferralReward::query()->where('referral_id', $referral->id)->sole();
        if ($dispute) {
            $purchase->forceFill(['dispute_status' => 'open', 'dispute_id' => 'disp_'.bin2hex(random_bytes(6)), 'disputed_at' => now()])->save();
            $this->assertSame(ReferralRewardService::CASE_OPENED, $this->evaluateHere($referral));
            $reward = $reward->fresh();
        }

        return ['referrer' => $referrer, 'friend' => $friend, 'referral' => $referral, 'purchase' => $purchase->fresh(), 'reward' => $reward];
    }

    private function refund(CoinPurchase $purchase): void
    {
        $purchase->forceFill(['refunded_minor' => (int) $purchase->amount_minor, 'status' => CoinPurchase::REFUNDED])->save();
    }

    /** @return Collection<int, ReferralEarningHold> */
    private function holdsOf(ReferralReward $reward, ?string $basis = null): Collection
    {
        return ReferralEarningHold::query()->where('referral_reward_id', $reward->id)->when($basis !== null, fn ($query) => $query->where('basis', $basis))->orderBy('id')->get();
    }

    private function evaluateHere(Referral $referral): string
    {
        return app(ReferralRewardService::class)->evaluate($referral->id, 'race');
    }

    /** Every reward is created pending: evaluate, then the admin approval credits it (the old automatic credit). */
    private function evaluateAndApproveHere(Referral $referral): void
    {
        $this->assertSame(ReferralRewardService::HELD, $this->evaluateHere($referral));
        $reward = ReferralReward::query()->where('referral_id', $referral->id)->sole();
        app(ReferralRewardService::class)->approve($reward, $this->admin(), 'Race test approval.');
    }

    /** A paid, eligible host on a fresh plan. */
    private function host(): User
    {
        return $this->girl($this->plan()->id);
    }

    /** @return array{0: User, 1: HostPayoutAccount} */
    private function hostWithPayout(): array
    {
        $host = $this->host();

        return [$host, $this->payoutAccount($host)];
    }

    private function referralFor(User $referrer, User $friend): Referral
    {
        $code = ReferralCode::query()->where('user_id', $referrer->id)->first()
            ?? (new ReferralCode)->forceFill(['user_id' => $referrer->id, 'code' => strtoupper(bin2hex(random_bytes(4))), 'is_active' => true]);
        $code->save();
        $referral = (new Referral)->forceFill([
            'referral_code_id' => $code->id, 'referrer_user_id' => $referrer->id, 'referred_user_id' => $friend->id,
            'referrer_account_type' => 'boy', 'referred_account_type' => 'boy', 'source' => Referral::SOURCE_APP,
        ]);
        $referral->save();

        return $referral->fresh();
    }

    private function purchase(User $user, int $amountMinor): CoinPurchase
    {
        $suffix = bin2hex(random_bytes(6));
        $coins = intdiv($amountMinor, 20);
        $package = CoinPackage::query()->create([
            'code' => 'FIN'.strtoupper(bin2hex(random_bytes(5))), 'name' => 'Referral hold race', 'coin_amount' => $coins, 'bonus_coins' => 0, 'price_minor' => $amountMinor,
            'currency_code' => 'INR', 'is_active' => true, 'display_order' => 999,
        ]);

        return CoinPurchase::query()->forceCreate([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => $coins, 'bonus_coins' => 0, 'total_coins' => $coins, 'amount_minor' => $amountMinor, 'currency' => 'INR',
            'idempotency_key' => 'rzp-seed-'.$suffix, 'provider' => 'razorpay', 'provider_order_id' => 'order_'.$suffix,
            'mode' => 'test', 'platform' => 'website', 'status' => CoinPurchase::CREATED,
        ]);
    }

    /** Settles the purchase here through the real webhook path (the queue is faked, so no evaluation runs). */
    private function settle(CoinPurchase $purchase): CoinPurchase
    {
        $paymentId = 'pay_'.bin2hex(random_bytes(6));
        $body = ['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => [
            'id' => $paymentId, 'order_id' => $purchase->provider_order_id, 'amount' => (int) $purchase->amount_minor, 'currency' => 'INR', 'status' => 'captured',
        ]]]];
        $this->assertSame('credited', app(RazorpayWebhookProcessor::class)->process('evt_'.bin2hex(random_bytes(8)), $body));
        $purchase = $purchase->fresh();
        $this->assertSame(CoinPurchase::PAID, $purchase->status);

        return $purchase;
    }

    /** Park every worker, hold the host's earnings wallet row, release the stages in order (observing each as blocked), then let go. */
    private function contendOnHostWallet(\stdClass $run, User $host, string $asset = 'earnings'): array
    {
        foreach ($run->stages as $stage) {
            $this->waitParked($run, $stage);
        }
        $this->holdRow('wallet_accounts', ['user_id' => $host->id, 'asset_type' => $asset]);
        $released = 0;
        foreach ($run->stages as $stage) {
            $this->release($run, $stage);
            $released += count(array_filter($run->stageOf, fn (int $s): bool => $s === $stage));
            $this->waitBlocked($run, $released);
        }
        foreach ($run->processes as $index => $process) {
            $this->assertTrue($process->isRunning(), 'Worker '.$index.' must still wait for the held host wallet lock.');
        }
        $this->commitHold();

        return $this->finish($run, blockedWorkers: array_keys($run->processes));
    }

    private function key(): string
    {
        return 'fin-rhold-'.bin2hex(random_bytes(8));
    }
}
