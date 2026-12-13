<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\ChatMessageAllowanceGrant;
use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\PaymentWebhookEvent;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\ChatMessagingService;
use App\Services\Payments\RazorpayWebhookProcessor;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\FinancialMySqlHarness;
use Tests\TestCase;

/**
 * Razorpay payments against the other money flows on a real MySQL database, with DETERMINISTIC contention
 * (see FinancialMySqlContention): workers are parked at the critical call on an advisory-lock gate, the contended wallet row
 * is held FOR UPDATE by the coordinator, and the lock is released only after the expected number of blocked workers was
 * observed. Nothing sleeps inside product code or the gateway fakes (Http::fake only, never real Razorpay).
 *
 * Run only against an explicitly provisioned, migrated, synthetic local MySQL database (see FinancialMySqlHarness).
 */
final class FinancialMySqlRazorpayContentionTest extends TestCase
{
    use FinancialMySqlContention;
    use FinancialMySqlHarness;

    private const KEY_SECRET = 'mysql_race_key_secret';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFinancialMySqlHarness();
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => self::KEY_SECRET, 'webhook_secret' => 'mysql_race_webhook_secret',
            'business_name' => 'Luvzy', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5,
            'enabled' => true, 'mode' => 'test', 'currency' => 'INR', 'platforms' => ['website' => true, 'android' => false, 'ios' => false],
            'order_expiry_minutes' => 1440,
        ]]);
    }

    protected function tearDown(): void
    {
        $this->tearDownFinancialMySqlContention();
        parent::tearDown();
    }

    /** @return array<string, array{0: list<int>}> stage per worker [razorpay worker, other worker]: who reaches the wallet lock queue first */
    public static function arrivalOrders(): array
    {
        return ['razorpay arrives first' => [[0, 1]], 'other flow arrives first' => [[1, 0]]];
    }

    // ---- a. Razorpay credit vs chat package purchase ----------------------------------------------------------------

    #[DataProvider('arrivalOrders')]
    public function test_razorpay_credit_and_chat_package_debit_both_apply_exactly_once(array $stageOf): void
    {
        $plan = $this->plan(chatLimit: 1, chatCoins: 40, videoRate: 40);
        $boy = $this->boy(100);
        $girl = $this->girl($plan->id);
        $conversation = $this->openConversation($boy, $girl);
        [, $purchase, $paymentId] = $this->orderedPurchase($boy);

        $run = $this->launch([
            ['rzp-webhook', $this->gateway($purchase, $paymentId) + ['event_id' => $this->eventId(), 'body' => $this->capturedBody($purchase, $paymentId)]],
            ['chat-send', ['conversation_id' => $conversation->id, 'sender_id' => $boy->id, 'body' => 'hello', 'key' => 'a-'.bin2hex(random_bytes(6))]],
        ], $stageOf, 'a-credit-vs-chat-pack');
        $out = $this->contendOnWallet($run, $boy, 2);

        $this->assertSame(['ok:credited', 'ok'], $out['results']);
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id)->count());
        $this->assertSame(1, $this->debits($boy), 'Exactly one chat package debit.');
        $this->assertSame(40, (int) WalletLedgerEntry::query()->where('reference_type', 'chat_message_allowance')->where('direction', 'debit')->whereIn('wallet_account_id', $this->walletIds($boy))->value('units'));
        $this->assertSame(1, ChatMessageAllowanceGrant::query()->where('conversation_id', $conversation->id)->where('grant_type', 'extension')->count());
        $this->assertSame(1, ChatMessage::query()->where('conversation_id', $conversation->id)->count());
        $this->assertSame($this->expectedHostPaise(40), $this->balance($girl, 'earnings'), 'Host earns once for the one package.');
        $this->assertSame(CoinPurchase::PAID, $purchase->fresh()->status);
        $this->assertWalletConserved($boy, 100 + 110 - 40, opening: 100);
    }

    #[DataProvider('arrivalOrders')]
    public function test_razorpay_credit_races_a_chat_send_that_needs_that_credit(array $stageOf): void
    {
        $plan = $this->plan(chatLimit: 1, chatCoins: 40, videoRate: 40);
        $boy = $this->boy();
        $this->ensureWallet($boy);
        $girl = $this->girl($plan->id);
        $conversation = $this->openConversation($boy, $girl);
        [, $purchase, $paymentId] = $this->orderedPurchase($boy);

        $run = $this->launch([
            ['rzp-webhook', $this->gateway($purchase, $paymentId) + ['event_id' => $this->eventId(), 'body' => $this->capturedBody($purchase, $paymentId)]],
            ['chat-send', ['conversation_id' => $conversation->id, 'sender_id' => $boy->id, 'body' => 'hello', 'key' => 'a2-'.bin2hex(random_bytes(6))]],
        ], $stageOf, 'a2-credit-vs-chat-needs-credit');
        $out = $this->contendOnWallet($run, $boy, 2);

        $this->assertSame('ok:credited', $out['results'][0]);
        $grants = ChatMessageAllowanceGrant::query()->where('conversation_id', $conversation->id)->where('grant_type', 'extension')->count();
        if ($out['results'][1] === 'ok') {
            // The credit landed first: the send paid its package from it.
            $this->evidence($run, ['branch' => 'credit-then-spend']);
            $this->assertSame(1, $this->debits($boy));
            $this->assertSame(1, $grants);
            $this->assertSame(1, ChatMessage::query()->where('conversation_id', $conversation->id)->count());
            $this->assertSame($this->expectedHostPaise(40), $this->balance($girl, 'earnings'));
            $this->assertWalletConserved($boy, 110 - 40);
        } else {
            // The send ran first, found no coins and was refused cleanly; the credit still landed.
            $this->evidence($run, ['branch' => 'spend-refused-then-credit']);
            $this->assertSame('http:409', $out['results'][1]);
            $this->assertSame(0, $this->debits($boy));
            $this->assertSame(0, $grants);
            $this->assertSame(0, ChatMessage::query()->where('conversation_id', $conversation->id)->count());
            $this->assertSame(0, $this->balance($girl, 'earnings'));
            $this->assertWalletConserved($boy, 110);
        }
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id)->count());
    }

    // ---- b. Razorpay credit vs call minute billing ------------------------------------------------------------------

    #[DataProvider('arrivalOrders')]
    public function test_razorpay_credit_and_call_minute_billing_both_apply_exactly_once(array $stageOf): void
    {
        $plan = $this->plan(videoRate: 40, commission: '30.00');
        $boy = $this->boy(500);
        $girl = $this->girl($plan->id);
        $call = $this->ongoingCall($boy, $girl, answeredAgoSec: 70, chargedMinutes: 1);
        $this->assertSame(460, $this->balance($boy));
        [, $purchase, $paymentId] = $this->orderedPurchase($boy);

        $run = $this->launch([
            ['rzp-webhook', $this->gateway($purchase, $paymentId) + ['event_id' => $this->eventId(), 'body' => $this->capturedBody($purchase, $paymentId)]],
            ['call-settle', ['call_id' => $call->id]],
        ], $stageOf, 'b-credit-vs-call-minute');
        $out = $this->contendOnWallet($run, $boy, 2);

        $this->assertSame(['ok:credited', 'ok:ongoing:2'], $out['results']);
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id)->count());
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:2")->count());
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:2:earning")->count());
        $fresh = $call->fresh();
        $this->assertSame(2, (int) $fresh->billed_minutes);
        $this->assertSame(80, (int) $fresh->coins_charged);
        $this->assertSame($this->expectedHostPaise() * 2, $this->balance($girl, 'earnings'));
        $this->assertWalletConserved($boy, 460 + 110 - 40, opening: 500);
    }

    #[DataProvider('arrivalOrders')]
    public function test_razorpay_credit_races_a_call_minute_that_needs_that_credit(array $stageOf): void
    {
        $plan = $this->plan(videoRate: 40, commission: '30.00');
        $boy = $this->boy(40);
        $girl = $this->girl($plan->id);
        $call = $this->ongoingCall($boy, $girl, answeredAgoSec: 70, chargedMinutes: 1);
        $this->assertSame(0, $this->balance($boy), 'The next call minute cannot be paid without the credit.');
        [, $purchase, $paymentId] = $this->orderedPurchase($boy);

        $run = $this->launch([
            ['rzp-webhook', $this->gateway($purchase, $paymentId) + ['event_id' => $this->eventId(), 'body' => $this->capturedBody($purchase, $paymentId)]],
            ['call-settle', ['call_id' => $call->id]],
        ], $stageOf, 'b2-credit-vs-call-needs-credit');
        $out = $this->contendOnWallet($run, $boy, 2);

        $this->assertSame('ok:credited', $out['results'][0]);
        $fresh = $call->fresh();
        if ($out['results'][1] === 'ok:ongoing:2') {
            $this->evidence($run, ['branch' => 'credit-then-minute']);
            $this->assertSame(2, (int) $fresh->billed_minutes);
            $this->assertSame($this->expectedHostPaise() * 2, $this->balance($girl, 'earnings'));
            $this->assertWalletConserved($boy, 110 - 40, opening: 40);
        } else {
            $this->evidence($run, ['branch' => 'minute-refused-then-credit']);
            $this->assertSame('ok:ended:1', $out['results'][1]);
            $this->assertSame('insufficient_balance', $fresh->end_reason);
            $this->assertSame(1, (int) $fresh->billed_minutes);
            $this->assertSame($this->expectedHostPaise(), $this->balance($girl, 'earnings'));
            $this->assertWalletConserved($boy, 110, opening: 40);
        }
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id)->count());
    }

    // ---- c. refund.processed clawback vs a spend, balance enough for only one ---------------------------------------

    #[DataProvider('arrivalOrders')]
    public function test_refund_clawback_and_chat_spend_with_balance_for_one_never_go_negative(array $stageOf): void
    {
        $plan = $this->plan(chatLimit: 1, chatCoins: 110, videoRate: 40);
        $boy = $this->boy();
        $girl = $this->girl($plan->id);
        $conversation = $this->openConversation($boy, $girl);
        [, $purchase, $paymentId] = $this->orderedPurchase($boy);
        $this->credit($purchase, $paymentId);
        $this->assertSame(110, $this->balance($boy), 'Exactly enough for either the refund clawback or the 110-coin package.');
        $refundId = 'rfnd_'.bin2hex(random_bytes(6));

        $run = $this->launch([
            ['rzp-webhook', $this->gateway($purchase, $paymentId) + ['event_id' => $this->eventId(), 'body' => $this->refundBody($purchase, $paymentId, $refundId, 2000)]],
            ['chat-send', ['conversation_id' => $conversation->id, 'sender_id' => $boy->id, 'body' => 'hello', 'key' => 'c-'.bin2hex(random_bytes(6))]],
        ], $stageOf, 'c1-refund-vs-chat-spend');
        $out = $this->contendOnWallet($run, $boy, 2);

        $purchase = $purchase->fresh();
        $this->assertSame(CoinPurchase::REFUNDED, $purchase->status);
        $this->assertSame(2000, (int) $purchase->refunded_minor);
        $this->assertSame([$refundId], $purchase->applied_refund_ids);
        $this->assertSame(110, (int) $purchase->coins_clawed_back + (int) $purchase->clawback_shortfall, 'Every owed coin is either clawed back or recorded as shortfall.');
        $this->assertSame(0, $this->balance($boy));
        $this->assertSame(110, $this->creditSum($boy));
        $this->assertSame(110, $this->debitSum($boy), 'Coins conserved: everything credited was debited exactly once, by the refund or the spend.');
        $refundDebits = WalletLedgerEntry::query()->where('reference_type', 'coin_purchase_refund')->where('reference_id', (string) $purchase->id)->count();
        $grants = ChatMessageAllowanceGrant::query()->where('conversation_id', $conversation->id)->where('grant_type', 'extension')->count();
        if ($out['results'][0] === 'ok:refunded') {
            $this->evidence($run, ['branch' => 'refund-first']);
            $this->assertSame('http:409', $out['results'][1]);
            $this->assertSame(110, (int) $purchase->coins_clawed_back);
            $this->assertSame(0, (int) $purchase->clawback_shortfall);
            $this->assertSame(1, $refundDebits);
            $this->assertSame(0, $grants);
            $this->assertSame(0, $this->balance($girl, 'earnings'));
        } else {
            $this->evidence($run, ['branch' => 'spend-first']);
            $this->assertSame('ok:refunded_with_shortfall', $out['results'][0]);
            $this->assertSame('ok', $out['results'][1]);
            $this->assertSame(0, (int) $purchase->coins_clawed_back);
            $this->assertSame(110, (int) $purchase->clawback_shortfall);
            $this->assertSame(0, $refundDebits, 'Nothing left to claw back, so no refund ledger row.');
            $this->assertSame(1, $grants);
            $this->assertSame($this->expectedHostPaise(110), $this->balance($girl, 'earnings'));
        }
        $this->assertWalletConserved($boy, 0);
    }

    #[DataProvider('arrivalOrders')]
    public function test_refund_clawback_and_call_minute_with_balance_for_one_never_go_negative(array $stageOf): void
    {
        $plan = $this->plan(videoRate: 40, commission: '30.00');
        $boy = $this->boy(40);
        $girl = $this->girl($plan->id);
        [, $purchase, $paymentId] = $this->orderedPurchase($boy);
        // Credit first: in the test process (agora.app_id null, paid calls not ready) a credit sweeps the caller's ongoing
        // billable call and would end it as connection_lost before the race. Seed the call (minute 1 debited) afterwards.
        $this->credit($purchase, $paymentId);
        $call = $this->ongoingCall($boy, $girl, answeredAgoSec: 70, chargedMinutes: 1);
        $this->assertSame(110, $this->balance($boy));
        $refundId = 'rfnd_'.bin2hex(random_bytes(6));

        $run = $this->launch([
            ['rzp-webhook', $this->gateway($purchase, $paymentId) + ['event_id' => $this->eventId(), 'body' => $this->refundBody($purchase, $paymentId, $refundId, 2000)]],
            ['call-settle', ['call_id' => $call->id]],
        ], $stageOf, 'c2-refund-vs-call-minute');
        $out = $this->contendOnWallet($run, $boy, 2);

        $purchase = $purchase->fresh();
        $fresh = $call->fresh();
        $this->assertSame(CoinPurchase::REFUNDED, $purchase->status);
        $this->assertSame(110, (int) $purchase->coins_clawed_back + (int) $purchase->clawback_shortfall);
        $this->assertSame(0, $this->balance($boy));
        if ($out['results'][0] === 'ok:refunded') {
            // Refund first: it took the whole balance, so the call minute was refused and the call ended.
            $this->evidence($run, ['branch' => 'refund-first']);
            $this->assertSame('ok:ended:1', $out['results'][1]);
            $this->assertSame('insufficient_balance', $fresh->end_reason);
            $this->assertSame(110, (int) $purchase->coins_clawed_back);
            $this->assertSame(0, (int) $purchase->clawback_shortfall);
            $this->assertSame($this->expectedHostPaise(), $this->balance($girl, 'earnings'));
        } else {
            // Minute first: 40 coins were spent, only 70 could be clawed back, 40 are shortfall.
            $this->evidence($run, ['branch' => 'minute-first']);
            $this->assertSame('ok:refunded_with_shortfall', $out['results'][0]);
            $this->assertSame('ok:ongoing:2', $out['results'][1]);
            $this->assertSame(70, (int) $purchase->coins_clawed_back);
            $this->assertSame(40, (int) $purchase->clawback_shortfall);
            $this->assertSame(2, (int) $fresh->billed_minutes);
            $this->assertSame($this->expectedHostPaise() * 2, $this->balance($girl, 'earnings'));
        }
        $this->assertSame(40 + 110, $this->debitSum($boy), 'Coins conserved: seed 40 + purchase 110 were all debited exactly once (minutes 1-2 and the refund clawback).');
        $this->assertWalletConserved($boy, 0, opening: 40);
    }

    // ---- d. two different users' payments: lock isolation ------------------------------------------------------------

    public function test_two_users_payments_credit_independently_and_one_users_wallet_lock_never_blocks_the_other(): void
    {
        $slow = $this->boy();
        $fast = $this->boy();
        $this->ensureWallet($slow);
        $this->ensureWallet($fast);
        [, $slowPurchase, $slowPayment] = $this->orderedPurchase($slow);
        [, $fastPurchase, $fastPayment] = $this->orderedPurchase($fast);

        $run = $this->launch([
            ['rzp-verify', $this->gateway($slowPurchase, $slowPayment)],
            ['rzp-webhook', $this->gateway($fastPurchase, $fastPayment) + ['event_id' => $this->eventId(), 'body' => $this->capturedBody($fastPurchase, $fastPayment)]],
        ], null, 'd-two-users-isolation');
        $this->waitParked($run);
        $this->holdRow('wallet_accounts', ['user_id' => $slow->id, 'asset_type' => 'coins']);
        $this->release($run);

        // The other user's payment finishes while the first user's wallet row is still locked...
        $this->waitExit($run, 1);
        $this->assertSame('ok:credited', trim($run->processes[1]->getOutput()));
        $blocked = $this->waitBlocked($run, 1);
        $this->assertTrue($this->running($run, 0), 'The payment on the locked wallet must still be waiting.');
        $this->assertSame(1, $blocked, 'Exactly one worker (the locked wallet) is blocked.');
        // ...as seen from an independent connection (committed state only).
        $this->assertSame('paid', $run->conn->table('coin_purchases')->where('id', $fastPurchase->id)->value('status'));
        $this->assertSame(110, (int) $run->conn->table('wallet_accounts')->where('user_id', $fast->id)->where('asset_type', 'coins')->value('balance_units'));
        $this->assertSame('created', $run->conn->table('coin_purchases')->where('id', $slowPurchase->id)->value('status'));
        $this->assertSame(0, (int) $run->conn->table('wallet_accounts')->where('user_id', $slow->id)->where('asset_type', 'coins')->value('balance_units'));
        $this->commitHold();
        $out = $this->finish($run, blockedWorkers: [0]);

        $this->assertSame(['ok:paid', 'ok:credited'], $out['results']);
        $this->assertLessThan(250.0, $out['lockMs'][1], 'The unrelated user must not have waited on any row lock.');
        foreach ([[$slow, $slowPurchase, $slowPayment], [$fast, $fastPurchase, $fastPayment]] as [$user, $purchase, $paymentId]) {
            $this->assertCreditedOnce($user, $purchase, $paymentId);
            $this->assertWalletConserved($user, 110);
            $this->assertSame(1, WalletLedgerEntry::query()->whereIn('wallet_account_id', $this->walletIds($user))->count(), 'Only this user\'s own credit is on the wallet.');
        }
    }

    // ---- e. verify endpoint + webhook job + reconciliation on one purchase ------------------------------------------

    public function test_http_verify_webhook_and_reconciliation_queue_on_one_purchase_and_credit_once(): void
    {
        $boy = $this->boy();
        $this->ensureWallet($boy);
        [, $purchase, $paymentId] = $this->orderedPurchase($boy);

        $run = $this->launch([
            ['rzp-http-verify', $this->gateway($purchase, $paymentId) + ['user_id' => $boy->id]],
            ['rzp-webhook', $this->gateway($purchase, $paymentId) + ['event_id' => $this->eventId(), 'body' => $this->capturedBody($purchase, $paymentId)]],
            ['rzp-reconcile', $this->gateway($purchase, $paymentId)],
        ], null, 'e1-http-verify-webhook-reconcile');
        $out = $this->contendOnWallet($run, $boy, 3);

        $results = $out['results'];
        sort($results);
        $this->assertSame(['http-verify:200:paid', 'ok:credited', 'ok:credited'], $results);
        $this->assertCreditedOnce($boy, $purchase, $paymentId);
        $this->assertSame(1, PaymentWebhookEvent::query()->where('coin_purchase_id', $purchase->id)->whereNotNull('processed_at')->count());
        $this->assertNull($purchase->fresh()->duplicate_payment_ids);
        $this->assertWalletConserved($boy, 110);
    }

    public function test_service_verify_webhook_and_reconciliation_released_together_credit_once(): void
    {
        $boy = $this->boy();
        $this->ensureWallet($boy);
        [, $purchase, $paymentId] = $this->orderedPurchase($boy);

        // Gate only (no held lock): all three are released at the same instant; whatever natural queueing occurs is recorded.
        $run = $this->launch([
            ['rzp-verify', $this->gateway($purchase, $paymentId)],
            ['rzp-webhook', $this->gateway($purchase, $paymentId) + ['event_id' => $this->eventId(), 'body' => $this->capturedBody($purchase, $paymentId)]],
            ['rzp-reconcile', $this->gateway($purchase, $paymentId)],
        ], null, 'e2-gate-only');
        $this->waitParked($run);
        $this->release($run);
        $out = $this->finish($run);

        $results = $out['results'];
        sort($results);
        $this->assertSame(['ok:credited', 'ok:credited', 'ok:paid'], $results);
        $this->assertCreditedOnce($boy, $purchase, $paymentId);
        $this->assertWalletConserved($boy, 110);
    }

    // ---- f. failure after the wallet update, before commit ---------------------------------------------------------

    /** @return array<string, array{0: string}> */
    public static function faultModes(): array
    {
        return ['exception, transaction rolled back by Laravel' => ['throw'], 'process crash, connection dropped mid-transaction' => ['exit']];
    }

    #[DataProvider('faultModes')]
    public function test_failure_after_the_wallet_update_leaves_no_partial_credit_and_reconciliation_credits_once(string $mode): void
    {
        $boy = $this->boy();
        $this->ensureWallet($boy);
        [, $purchase, $paymentId] = $this->orderedPurchase($boy);

        $run = $this->launch([['rzp-verify', $this->gateway($purchase, $paymentId) + ['fault' => ['mode' => $mode]]]], null, 'f1-fault-'.$mode);
        $this->waitParked($run);
        $this->release($run);
        $this->waitFile($run, 'midtx-0');

        // Mid-transaction: the wallet and ledger writes exist only inside the open transaction (rows are locked, nothing committed).
        $this->assertRowLocked($run, 'coin_purchases', (int) $purchase->id);
        $this->assertRowLocked($run, 'wallet_accounts', (int) WalletAccount::query()->where('user_id', $boy->id)->where('asset_type', 'coins')->value('id'));
        $this->assertSame(0, (int) $run->conn->table('wallet_accounts')->where('user_id', $boy->id)->where('asset_type', 'coins')->value('balance_units'));
        $this->assertSame(0, $run->conn->table('wallet_ledger_entries')->where('idempotency_key', 'coin-purchase:'.$purchase->id)->count());
        touch($run->barrier.'/proceed-0');
        $out = $this->finish($run, allowedExitCodes: [99]);

        if ($mode === 'exit') {
            $this->assertSame(99, $out['codes'][0]);
        } else {
            $this->assertSame('injected-fault', $out['results'][0]);
        }
        $fresh = $purchase->fresh();
        $this->assertSame(CoinPurchase::CREATED, $fresh->status, 'The purchase must not be marked paid.');
        $this->assertNull($fresh->provider_payment_id);
        $this->assertNull($fresh->wallet_ledger_entry_id);
        $this->assertSame(0, $this->balance($boy), 'No partial credit.');
        $this->assertSame(0, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id)->count());
        $this->assertSame(0, WalletLedgerEntry::query()->whereIn('wallet_account_id', $this->walletIds($boy))->count());
        $this->assertWalletConserved($boy, 0);

        // A later reconciliation finalizes it exactly once, and a repeat is a harmless no-op.
        $this->assertSame(['ok:credited'], $this->race([['rzp-reconcile', $this->gateway($purchase, $paymentId)]]));
        $this->assertCreditedOnce($boy, $purchase, $paymentId);
        $this->assertSame(['ok:credited'], $this->race([['rzp-reconcile', $this->gateway($purchase, $paymentId)]]));
        $this->assertCreditedOnce($boy, $purchase, $paymentId);
        $this->assertWalletConserved($boy, 110);
    }

    public function test_a_crash_after_the_wallet_update_while_the_webhook_is_queued_behind_it_credits_once(): void
    {
        $boy = $this->boy();
        $this->ensureWallet($boy);
        [, $purchase, $paymentId] = $this->orderedPurchase($boy);

        $run = $this->launch([
            ['rzp-verify', $this->gateway($purchase, $paymentId) + ['fault' => ['mode' => 'exit']]],
            ['rzp-webhook', $this->gateway($purchase, $paymentId) + ['event_id' => $this->eventId(), 'body' => $this->capturedBody($purchase, $paymentId)]],
        ], [0, 1], 'f2-crash-with-queued-webhook');
        $this->waitParked($run, 0);
        $this->waitParked($run, 1);
        $this->release($run, 0);
        $this->waitFile($run, 'midtx-0');
        $this->release($run, 1);
        // The webhook is now queued behind the crashing transaction's purchase row lock.
        $this->waitBlocked($run, 1);
        $this->assertTrue($this->running($run, 1), 'The webhook must be waiting for the open transaction.');
        $this->assertSame(0, (int) $run->conn->table('wallet_accounts')->where('user_id', $boy->id)->where('asset_type', 'coins')->value('balance_units'));
        touch($run->barrier.'/proceed-0');
        $out = $this->finish($run, blockedWorkers: [1], allowedExitCodes: [99]);

        $this->assertSame(99, $out['codes'][0]);
        $this->assertSame('ok:credited', $out['results'][1]);
        $this->assertCreditedOnce($boy, $purchase, $paymentId);
        $this->assertWalletConserved($boy, 110);
    }

    // ---- sequencing helpers ------------------------------------------------------------------------------------------

    /**
     * Park every stage, hold the boy's coin wallet row, release stage by stage (fixing the arrival order) while waiting for
     * the released workers to queue, then free the lock and collect the results. All workers must report a real lock wait.
     *
     * @return array{results: list<string>, codes: list<int|null>, lockMs: list<float>, maxStuck: int}
     */
    private function contendOnWallet(\stdClass $run, User $user, int $expectedBlocked): array
    {
        foreach ($run->stages as $stage) {
            $this->waitParked($run, $stage);
        }
        $this->holdRow('wallet_accounts', ['user_id' => $user->id, 'asset_type' => 'coins']);
        $released = 0;
        foreach ($run->stages as $stage) {
            $this->release($run, $stage);
            $released += count(array_filter($run->stageOf, fn (int $s): bool => $s === $stage));
            $this->waitBlocked($run, min($released, $expectedBlocked));
        }
        foreach ($run->processes as $index => $process) {
            $this->assertTrue($process->isRunning(), 'Worker '.$index.' must still be waiting for the held wallet lock.');
        }
        $this->commitHold();

        $out = $this->finish($run, blockedWorkers: array_keys($run->processes));
        $this->assertGreaterThanOrEqual($expectedBlocked, $out['maxStuck'], 'A real lock wait was observed.');

        return $out;
    }

    private function waitFile(\stdClass $run, string $name): void
    {
        $deadline = microtime(true) + 20;
        while (! is_file($run->barrier.'/'.$name) && microtime(true) < $deadline) {
            usleep(10000);
        }
        $this->assertFileExists($run->barrier.'/'.$name, $this->stderrOf($run));
    }

    /** A row another open transaction holds FOR UPDATE: NOWAIT fails at once (MySQL error 3572). */
    private function assertRowLocked(\stdClass $run, string $table, int $id): void
    {
        try {
            $run->conn->select("SELECT id FROM {$table} WHERE id = ? FOR UPDATE NOWAIT", [$id]);
        } catch (QueryException $exception) {
            $this->assertSame(3572, (int) ($exception->errorInfo[1] ?? 0), $exception->getMessage());

            return;
        }
        $this->fail("Row {$table}#{$id} should be locked by the worker's open transaction.");
    }

    // ---- fixtures and assertions -------------------------------------------------------------------------------------

    /** @return array{0: User, 1: CoinPurchase, 2: string} */
    private function orderedPurchase(?User $user = null): array
    {
        $user ??= $this->boy();
        $package = CoinPackage::query()->create([
            'code' => 'FIN'.strtoupper(bin2hex(random_bytes(5))), 'name' => 'Starter', 'coin_amount' => 100, 'bonus_coins' => 10, 'price_minor' => 2000,
            'currency_code' => 'INR', 'is_active' => true, 'display_order' => 999,
        ]);
        $suffix = bin2hex(random_bytes(6));
        $purchase = CoinPurchase::query()->forceCreate([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => 100, 'bonus_coins' => 10, 'total_coins' => 110, 'amount_minor' => 2000, 'currency' => 'INR',
            'idempotency_key' => 'rzp-seed-'.$suffix, 'provider' => 'razorpay', 'provider_order_id' => 'order_'.$suffix,
            'mode' => 'test', 'platform' => 'website', 'status' => CoinPurchase::CREATED,
        ]);

        return [$user, $purchase, 'pay_'.$suffix];
    }

    private function ensureWallet(User $user): void
    {
        app(MemberWalletService::class)->coinWallet($user);
    }

    private function openConversation(User $boy, User $girl): ChatConversation
    {
        $payload = app(ChatMessagingService::class)->open($boy, $girl->id);

        return ChatConversation::query()->findOrFail((int) $payload['id']);
    }

    /** @return array<string, mixed> */
    private function gateway(CoinPurchase $purchase, string $paymentId): array
    {
        return ['purchase_id' => $purchase->id, 'payment_id' => $paymentId, 'order_id' => (string) $purchase->provider_order_id, 'amount' => 2000, 'payment_status' => 'captured'];
    }

    private function eventId(): string
    {
        return 'evt_'.bin2hex(random_bytes(8));
    }

    /** @return array<string, mixed> */
    private function capturedBody(CoinPurchase $purchase, string $paymentId, string $event = 'payment.captured'): array
    {
        $payment = ['entity' => ['id' => $paymentId, 'order_id' => $purchase->provider_order_id, 'amount' => 2000, 'currency' => 'INR', 'status' => 'captured']];

        return ['event' => $event, 'payload' => ['payment' => $payment]];
    }

    /** @return array<string, mixed> */
    private function refundBody(CoinPurchase $purchase, string $paymentId, string $refundId, int $amount): array
    {
        return ['event' => 'refund.processed', 'payload' => [
            'refund' => ['entity' => ['id' => $refundId, 'payment_id' => $paymentId, 'amount' => $amount, 'currency' => 'INR', 'status' => 'processed']],
            'payment' => ['entity' => ['id' => $paymentId, 'order_id' => $purchase->provider_order_id, 'amount' => 2000, 'currency' => 'INR', 'status' => 'refunded']],
        ]];
    }

    /** Credit the purchase in this process (setup for the refund races) through the real webhook path. */
    private function credit(CoinPurchase $purchase, string $paymentId): void
    {
        Http::fake();
        $this->assertSame('credited', app(RazorpayWebhookProcessor::class)->process($this->eventId(), $this->capturedBody($purchase, $paymentId)));
        $this->assertSame(CoinPurchase::PAID, $purchase->fresh()->status);
    }

    private function assertCreditedOnce(User $user, CoinPurchase $purchase, string $paymentId): void
    {
        $purchase = $purchase->fresh();
        $this->assertSame(CoinPurchase::PAID, $purchase->status);
        $this->assertSame($paymentId, $purchase->provider_payment_id);
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id)->count());
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase')->where('reference_id', (string) $purchase->id)->count());
        $this->assertSame(110, $this->balance($user));
        $this->assertNotNull($purchase->wallet_ledger_entry_id);
    }

    private function balance(User $user, string $asset = 'coins'): int
    {
        return (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', $asset)->value('balance_units');
    }

    /** @return list<int> */
    private function walletIds(User $user): array
    {
        return WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    private function debits(User $user): int
    {
        return WalletLedgerEntry::query()->whereIn('wallet_account_id', $this->walletIds($user))->where('direction', 'debit')->count();
    }

    private function creditSum(User $user): int
    {
        return (int) WalletLedgerEntry::query()->whereIn('wallet_account_id', $this->walletIds($user))->where('direction', 'credit')->sum('units');
    }

    private function debitSum(User $user): int
    {
        return (int) WalletLedgerEntry::query()->whereIn('wallet_account_id', $this->walletIds($user))->where('direction', 'debit')->sum('units');
    }
}
