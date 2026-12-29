<?php

declare(strict_types=1);

/**
 * Separate-process worker for the MySQL financial race tests (see Tests\Feature\Concerns\FinancialMySqlHarness).
 *
 * Legacy form (debit only): worker.php <walletId> <key> <barrier> <worker>
 * Operation form:           worker.php <operation> <barrier> <worker>   (payload: <barrier>/payload-<worker>.json)
 *
 * Every operation signals ready-<worker>, waits for the shared start file, writes attempt-<worker> immediately before
 * the service call, and prints one result token on stdout with exit 0 (anything unexpected goes to stderr, exit 1).
 */

use App\Models\AdminUser;
use App\Models\CallGiftRequest;
use App\Models\CallSession;
use App\Models\ChatConversation;
use App\Models\CoinPurchase;
use App\Models\CoinPurchaseRefund;
use App\Models\ReferralReward;
use App\Models\SpotlightBooking;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WithdrawalRequest;
use App\Services\Admin\WalletLedgerService;
use App\Services\Admin\WithdrawalReviewService;
use App\Services\Admin\WithdrawalRiskPresenter;
use App\Services\Calls\CallBillingService;
use App\Services\Calls\CallException;
use App\Services\Calls\CallGiftService;
use App\Services\Calls\CallService;
use App\Services\ChatMessagingService;
use App\Services\HostWithdrawalService;
use App\Services\Payments\CoinPurchaseRefundService;
use App\Services\Payments\CoinPurchaseService;
use App\Services\Payments\OrderExpired;
use App\Services\Payments\PaymentRepairService;
use App\Services\Payments\RazorpayReconciliationService;
use App\Services\Payments\RazorpayWebhookProcessor;
use App\Services\Payments\RefundSettlementService;
use App\Services\Referrals\ReferralActionRejected;
use App\Services\Referrals\ReferralRewardService;
use App\Services\Spotlight\SpotlightBookingService;
use App\Services\Wallet\HostEarningsCreditService;
use App\Services\Wallet\InsufficientWalletBalance;
use App\Services\Wallet\MemberWalletService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (getenv('FINANCIAL_MYSQL_ENABLED') !== '1' || ! preg_match('/\Aluvzy_financial_test_[a-f0-9]{12}\z/', (string) getenv('DB_DATABASE')) || getenv('DB_HOST') !== '127.0.0.1') {
    exit(2);
}

if (isset($argv[1]) && is_numeric($argv[1])) {
    // Backward compatible form used by FinancialMySqlConcurrencyTest.
    [, $walletId, $key, $barrier, $worker] = $argv;
    $operation = 'debit';
    $payload = ['wallet_id' => (int) $walletId, 'key' => $key];
} else {
    [, $operation, $barrier, $worker] = $argv;
    $payload = json_decode((string) file_get_contents($barrier.'/payload-'.$worker.'.json'), true, 512, JSON_THROW_ON_ERROR);
}

file_put_contents($barrier.'/ready-'.$worker, 'ready');
$deadline = microtime(true) + 20;
while (! is_file($barrier.'/start')) {
    if (microtime(true) > $deadline) {
        exit(3);
    }
    usleep(10000);
}

// Optional deterministic contention hooks (payload keys, used by FinancialMySqlContention; absent for every older test):
//   gate   MySQL advisory lock name. The worker parks on GET_LOCK(gate) right before the service call (after attempt-<worker>)
//          until the coordinator releases it, so all workers are provably at the critical call together.
//   fault  {mode: throw|exit}. When the coin purchase is marked paid AFTER the wallet row was updated (inside the open
//          settle transaction), write midtx-<worker>, wait for proceed-<worker>, then throw (rollback) or exit(99) (hard crash).
// The slowest statement time (gate wait excluded) is written to lockms-<worker> so a lock wait is measurable without PROCESS rights.
$gate = isset($payload['gate']) ? preg_replace('/[^A-Za-z0-9_]/', '', (string) $payload['gate']) : null;
$lockMs = 0.0;
if ($gate !== null || isset($payload['fault'])) {
    DB::listen(static function (QueryExecuted $query) use (&$lockMs): void {
        // Any statement except the gate wait itself: a lock wait can hit a locking read, an UPDATE or an INSERT (foreign key check).
        if (stripos($query->sql, 'get_lock') === false) {
            $lockMs = max($lockMs, (float) $query->time);
        }
    });
    register_shutdown_function(static function () use (&$lockMs, $barrier, $worker): void {
        @file_put_contents($barrier.'/lockms-'.$worker, (string) round($lockMs, 1));
    });
}
if (isset($payload['fault'])) {
    $walletUpdated = false;
    $faultFired = false;
    $faultMode = (string) ($payload['fault']['mode'] ?? 'throw');
    DB::listen(static function (QueryExecuted $query) use (&$walletUpdated, &$faultFired, $faultMode, $barrier, $worker): void {
        $sql = strtolower($query->sql);
        if (str_starts_with($sql, 'update `wallet_accounts`')) {
            $walletUpdated = true;
        }
        if ($faultFired || ! $walletUpdated || ! str_starts_with($sql, 'update `coin_purchases`') || ! in_array(CoinPurchase::PAID, $query->bindings, true)) {
            return;
        }
        $faultFired = true;
        file_put_contents($barrier.'/midtx-'.$worker, 'midtx');
        $deadline = microtime(true) + 20;
        while (! is_file($barrier.'/proceed-'.$worker)) {
            if (microtime(true) > $deadline) {
                exit(5);
            }
            usleep(10000);
        }
        if ($faultMode === 'exit') {
            exit(99);
        }

        throw new RzpInjectedFault('Injected failure after the wallet update, before commit.');
    });
}

final class RzpInjectedFault extends RuntimeException {}

$attempt = static function () use ($barrier, $worker, $gate, $payload): void {
    if (($payload['outer_snapshot'] ?? false) === true) {
        $userId = (int) ($payload['sender_id'] ?? $payload['buyer_id'] ?? 0);
        if ($userId <= 0) {
            throw new InvalidArgumentException('An outer snapshot needs a synthetic buyer id.');
        }
        DB::beginTransaction();
        // A consistent read before the service call establishes an older MySQL REPEATABLE READ snapshot.
        DB::table('users')->where('id', $userId)->value('id');
    }
    file_put_contents($barrier.'/attempt-'.$worker, 'attempt');
    if ($gate === null) {
        return;
    }
    // Publish this connection id so the coordinator only ever counts ITS workers as blocked (other sessions may share the database).
    file_put_contents($barrier.'/connid-'.$worker, (string) (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id);
    // The gate name is a sanitized random token, inlined so the parked statement is identifiable in the processlist.
    if ((int) (DB::selectOne("SELECT GET_LOCK('{$gate}', 20) AS got")->got ?? 0) !== 1) {
        throw new RuntimeException('Gate lock timeout.');
    }
    DB::selectOne("SELECT RELEASE_LOCK('{$gate}') AS released");
};

// Razorpay operations: synthetic test-mode credentials, and Http::fake instead of the network (never real Razorpay).
$rzpKeySecret = 'mysql_race_key_secret';
$rzpConfigure = static function () use ($rzpKeySecret): void {
    config(['services.razorpay' => [
        'key_id' => 'rzp_test_publicid', 'key_secret' => $rzpKeySecret, 'webhook_secret' => 'mysql_race_webhook_secret',
        'business_name' => 'Luvzy', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5,
        'enabled' => true, 'mode' => 'test', 'currency' => 'INR', 'platforms' => ['website' => true, 'android' => false, 'ios' => false],
        'order_expiry_minutes' => 1440,
    ]]);
};
/** The Razorpay payment entity the faked gateway answers with. */
$rzpPayment = static fn (array $payload): array => [
    'id' => (string) $payload['payment_id'], 'order_id' => (string) $payload['order_id'], 'amount' => (int) $payload['amount'],
    'currency' => 'INR', 'status' => (string) ($payload['payment_status'] ?? 'captured'),
];

// Optional payload key sync_queue: run queued work (the referral evaluation hooks) in this process right after the
// operation's commit, instead of dropping it on the null queue. Absent for every older test.
if (($payload['sync_queue'] ?? false) === true) {
    config(['queue.default' => 'sync']);
}

try {
    switch ($operation) {
        case 'debit':
            $wallet = WalletAccount::query()->findOrFail((int) $payload['wallet_id']);
            $attempt();
            app(MemberWalletService::class)->debit($wallet, (int) ($payload['units'] ?? 10), $payload['key'], 'financial_mysql_test', $payload['key'], 'Synthetic concurrent debit');
            echo 'ok';
            break;
        case 'chat-send':
            $conversation = ChatConversation::query()->findOrFail((int) $payload['conversation_id']);
            $sender = User::query()->findOrFail((int) $payload['sender_id']);
            $attempt();
            app(ChatMessagingService::class)->send($conversation, $sender, (string) $payload['body'], (string) $payload['key']);
            if (($payload['outer_snapshot'] ?? false) === true) {
                DB::commit();
            }
            echo 'ok';
            break;
        case 'chat-buy':
            $conversation = ChatConversation::query()->findOrFail((int) $payload['conversation_id']);
            $buyer = User::query()->findOrFail((int) $payload['buyer_id']);
            $attempt();
            app(ChatMessagingService::class)->purchaseExtension($conversation, $buyer, (string) $payload['key'], isset($payload['expected_coins']) ? (int) $payload['expected_coins'] : null);
            if (($payload['outer_snapshot'] ?? false) === true) {
                DB::commit();
            }
            echo 'ok';
            break;
        case 'spotlight-book':
            $buyer = User::query()->findOrFail((int) $payload['buyer_id']);
            $attempt();
            app(SpotlightBookingService::class)->book($buyer, [(string) $payload['date']], (string) $payload['key']);
            if (($payload['outer_snapshot'] ?? false) === true) {
                DB::commit();
            }
            echo 'ok';
            break;
        case 'call-settle':
            $call = CallSession::query()->findOrFail((int) $payload['call_id']);
            $attempt();
            $settled = app(CallBillingService::class)->settle($call);
            echo 'ok:'.$settled->status.':'.$settled->billed_minutes;
            break;
        case 'call-leave':
            $call = CallSession::query()->findOrFail((int) $payload['call_id']);
            $attempt();
            app(CallService::class)->handleProviderLeave((string) $call->channel_name, (int) $payload['uid'], (int) ($payload['reason'] ?? 1), CarbonImmutable::parse($payload['left_at']));
            echo 'ok';
            break;
        case 'earning-credit':
            $host = User::query()->findOrFail((int) $payload['host_id']);
            $attempt();
            app(HostEarningsCreditService::class)->credit($host, (int) $payload['paise'], (string) $payload['key'], 'call_minute_earning', (string) $payload['key'], 'Synthetic');
            echo 'ok';
            break;
        case 'withdraw-create':
            $host = User::query()->findOrFail((int) $payload['host_id']);
            $attempt();
            $withdrawal = app(HostWithdrawalService::class)->create($host, (string) $payload['amount'], (int) $payload['payout_account_id'], (string) $payload['key']);
            echo 'ok:'.$withdrawal->getKey();
            break;
        case 'withdraw-review':
            $withdrawal = WithdrawalRequest::query()->findOrFail((int) $payload['withdrawal_id']);
            $admin = AdminUser::query()->findOrFail((int) $payload['admin_id']);
            $attempt();
            app(WithdrawalReviewService::class)->transition(Request::create('/admin/withdrawals/x', 'PATCH'), $admin, $withdrawal, (string) $payload['to'], (string) $payload['reason'], null, (bool) ($payload['acknowledge_funding_risk'] ?? false), false, $payload['seen_funding_flags'] ?? (! empty($payload['acknowledge_funding_risk']) ? app(WithdrawalRiskPresenter::class)->panel((int) $withdrawal->user_id)['flagsHash'] : null));
            echo 'ok';
            break;
        case 'rzp-create-order':
            $rzpConfigure();
            $user = User::query()->findOrFail((int) $payload['user_id']);
            Http::fake(['api.razorpay.com/v1/orders' => Http::response(['id' => (string) $payload['order_id'], 'amount' => (int) $payload['amount'], 'currency' => 'INR'])]);
            $attempt();
            $purchase = app(CoinPurchaseService::class)->createOrder($user, (int) $payload['package_id'], (string) $payload['key']);
            echo 'ok:'.$purchase->getKey().':'.$purchase->provider_order_id;
            break;
        case 'rzp-verify':
            $rzpConfigure();
            $purchase = CoinPurchase::query()->findOrFail((int) $payload['purchase_id']);
            Http::fake(['api.razorpay.com/v1/payments/*' => Http::response($rzpPayment($payload))]);
            $orderId = (string) $purchase->provider_order_id;
            $signature = hash_hmac('sha256', $orderId.'|'.$payload['payment_id'], $rzpKeySecret);
            $attempt();
            $verified = app(CoinPurchaseService::class)->verify($purchase, $orderId, (string) $payload['payment_id'], $signature);
            echo 'ok:'.$verified->status;
            break;
        case 'rzp-http-verify':
            // The member's checkout verify endpoint through the real HTTP kernel (routes, middleware, validation, controller).
            $rzpConfigure();
            $user = User::query()->findOrFail((int) $payload['user_id']);
            $purchase = CoinPurchase::query()->findOrFail((int) $payload['purchase_id']);
            Http::fake(['api.razorpay.com/v1/payments/*' => Http::response($rzpPayment($payload))]);
            $orderId = (string) $purchase->provider_order_id;
            $signature = hash_hmac('sha256', $orderId.'|'.$payload['payment_id'], $rzpKeySecret);
            Sanctum::actingAs($user, ['*']);
            $request = Request::create('/api/v1/wallet/orders/'.$purchase->getKey().'/verify', 'POST', [
                'razorpay_order_id' => $orderId, 'razorpay_payment_id' => (string) $payload['payment_id'], 'razorpay_signature' => $signature,
            ], [], [], ['HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => '203.0.113.'.random_int(1, 250)]);
            $attempt();
            $response = $app->handle($request);
            $body = json_decode((string) $response->getContent(), true);
            echo 'http-verify:'.$response->getStatusCode().':'.($body['data']['order']['status'] ?? 'none');
            break;
        case 'rzp-webhook':
            $rzpConfigure();
            Http::fake(['api.razorpay.com/v1/payments/*' => Http::response($rzpPayment($payload))]);
            $attempt();
            echo 'ok:'.app(RazorpayWebhookProcessor::class)->process((string) $payload['event_id'], $payload['body']);
            break;
        case 'rzp-finalize':
            // Two authorized payments on one order: the gateway fake records every capture call in a shared file.
            $rzpConfigure();
            $purchase = CoinPurchase::query()->findOrFail((int) $payload['purchase_id']);
            $captureLog = (string) $payload['capture_log'];
            Http::fake(function (Illuminate\Http\Client\Request $request) use ($payload, $rzpPayment, $captureLog) {
                if (str_ends_with($request->url(), '/capture')) {
                    file_put_contents($captureLog, $payload['payment_id'].PHP_EOL, FILE_APPEND | LOCK_EX);
                    usleep(400000); // keep the row lock held long enough for the other process to queue behind it

                    return Http::response($rzpPayment([...$payload, 'payment_status' => 'captured']));
                }

                return Http::response($rzpPayment([...$payload, 'payment_status' => 'authorized']));
            });
            $attempt();
            echo 'ok:'.app(CoinPurchaseService::class)->finalizePayment($purchase, (string) $payload['payment_id'])['outcome'];
            break;
        case 'rzp-reconcile':
            $rzpConfigure();
            $purchase = CoinPurchase::query()->findOrFail((int) $payload['purchase_id']);
            Http::fake([
                'api.razorpay.com/v1/orders/*/payments' => Http::response(['entity' => 'collection', 'count' => 1, 'items' => [$rzpPayment($payload)]]),
                'api.razorpay.com/v1/payments/*' => Http::response($rzpPayment($payload)),
            ]);
            $attempt();
            echo 'ok:'.app(RazorpayReconciliationService::class)->reconcilePurchase($purchase);
            break;
        case 'rzp-admin-repair':
            // The admin repair of a captured-but-uncredited purchase (same service the discrepancy review page calls).
            $rzpConfigure();
            $purchase = CoinPurchase::query()->findOrFail((int) $payload['purchase_id']);
            Http::fake([
                'api.razorpay.com/v1/orders/*/payments' => Http::response(['entity' => 'collection', 'count' => 1, 'items' => [$rzpPayment($payload)]]),
                'api.razorpay.com/v1/payments/*' => Http::response($rzpPayment($payload)),
            ]);
            $attempt();
            echo 'ok:'.app(PaymentRepairService::class)->repairPurchase($purchase);
            break;
        case 'call-admin-end':
        case 'call-end':
            // Paid calling must be "ready" for the end paths to run: same synthetic readiness values as the gift operations.
            config([
                'agora.app_id' => '970CA35de60c44645bbae8a215061b33', 'agora.app_certificate' => '5CFd2fd1755d40ecb72977518be15d3b',
                'agora.paid_enforcement_verified' => true, 'agora.rest.customer_id' => 'fixture-customer',
                'agora.rest.customer_secret' => 'fixture-secret', 'agora.rest.base_url' => 'http://127.0.0.1:9', 'agora.ncs_secret' => 'fixture-ncs',
            ]);
            $call = CallSession::query()->findOrFail((int) $payload['call_id']);
            $attempt();
            if ($operation === 'call-end') {
                $actor = User::query()->findOrFail((int) $payload['user_id']);
                app(CallService::class)->end($actor, $call);
                echo 'ok';
                break;
            }
            try {
                app(CallService::class)->endByAdmin($call);
                echo 'ok';
            } catch (ValidationException) {
                echo 'ok:already-ended';
            }
            break;
        case 'gift-send':
        case 'gift-accept':
        case 'gift-cancel':
            // In-call gifts. A billable ongoing call is only kept alive by lockAndSettle when paid calls are "ready": use the
            // same synthetic readiness values as the call fixtures (the local-only REST endpoint prevents real Agora requests).
            config([
                'agora.app_id' => '970CA35de60c44645bbae8a215061b33', 'agora.app_certificate' => '5CFd2fd1755d40ecb72977518be15d3b',
                'agora.paid_enforcement_verified' => true, 'agora.rest.customer_id' => 'fixture-customer',
                'agora.rest.customer_secret' => 'fixture-secret', 'agora.rest.base_url' => 'http://127.0.0.1:9', 'agora.ncs_secret' => 'fixture-ncs',
            ]);
            $call = CallSession::query()->findOrFail((int) $payload['call_id']);
            if ($operation === 'gift-send') {
                $actor = User::query()->findOrFail((int) $payload['sender_id']);
                $attempt();
                $sent = app(CallGiftService::class)->send($actor, $call, (int) $payload['gift_id'], (string) $payload['key'], isset($payload['expected_coins']) ? (int) $payload['expected_coins'] : null);
                echo 'ok:'.$sent->getKey();
            } elseif ($operation === 'gift-accept') {
                $actor = User::query()->findOrFail((int) $payload['caller_id']);
                $request = CallGiftRequest::query()->findOrFail((int) $payload['request_id']);
                $attempt();
                $sent = app(CallGiftService::class)->accept($actor, $call, $request, (string) $payload['key']);
                echo 'ok:'.$sent->getKey();
            } else {
                $actor = User::query()->findOrFail((int) $payload['host_id']);
                $request = CallGiftRequest::query()->findOrFail((int) $payload['request_id']);
                $attempt();
                $closed = app(CallGiftService::class)->cancel($actor, $call, $request);
                echo 'ok:'.$closed->status;
            }
            break;
        case 'referral-evaluate':
            // The referral reward engine (the same call EvaluateReferral and the nightly sweep make); the gateway answers from Http::fake.
            $rzpConfigure();
            Http::fake(['api.razorpay.com/*' => Http::response(['status' => 'captured'])]);
            $attempt();
            echo 'ok:'.app(ReferralRewardService::class)->evaluate((int) $payload['referral_id'], 'race');
            break;
        case 'referral-resolve':
            // Admin resolve of a referral case (releases its host earnings holds), the same service call the controller makes.
            $reward = ReferralReward::query()->findOrFail((int) $payload['reward_id']);
            $admin = AdminUser::query()->findOrFail((int) $payload['admin_id']);
            $attempt();
            try {
                app(ReferralRewardService::class)->resolveCase($reward, $admin, (string) ($payload['note'] ?? 'Race resolve'));
                echo 'ok';
            } catch (ReferralActionRejected $rejected) {
                echo 'rejected:'.$rejected->reason;
            }
            break;
        case 'referral-approve':
        case 'referral-void':
            // Admin approval (the only credit) or rejection of a pending referral reward, the same service calls the controller makes.
            // Approval re-reads the friend's payments, which needs the payment mode configured like the evaluation worker.
            $rzpConfigure();
            Http::fake(['api.razorpay.com/*' => Http::response(['status' => 'captured'])]);
            $reward = ReferralReward::query()->findOrFail((int) $payload['reward_id']);
            $admin = AdminUser::query()->findOrFail((int) $payload['admin_id']);
            $attempt();
            try {
                if ($operation === 'referral-approve') {
                    app(ReferralRewardService::class)->approve($reward, $admin, (string) ($payload['note'] ?? 'Race approve'));
                    echo 'ok:credited';
                } else {
                    app(ReferralRewardService::class)->void($reward, $admin, (string) ($payload['note'] ?? 'Race reject'));
                    echo 'ok:voided';
                }
            } catch (ReferralActionRejected $rejected) {
                echo 'rejected:'.$rejected->reason;
            }
            break;
        case 'rzp-refund-request':
            // The admin refund request (coin hold) through the real service; the gateway answers from Http::fake.
            $rzpConfigure();
            $admin = AdminUser::query()->findOrFail((int) $payload['admin_id']);
            $purchase = CoinPurchase::query()->findOrFail((int) $payload['purchase_id']);
            Http::fake(['api.razorpay.com/v1/payments/*/refund' => Http::response([
                'id' => (string) $payload['provider_refund_id'], 'payment_id' => (string) $purchase->provider_payment_id,
                'amount' => (int) $payload['amount_minor'], 'currency' => 'INR', 'status' => 'pending',
            ])]);
            $attempt();
            $refundResult = app(CoinPurchaseRefundService::class)->request(Request::create('/admin/refunds', 'POST'), $admin, $purchase, (int) $payload['amount_minor'], (string) $payload['reason'], (string) $payload['key']);
            echo 'ok:'.$refundResult['refund']->getKey().':'.($refundResult['replayed'] ? 'replayed' : 'new');
            break;
        case 'refund-fail-unconfirmed':
            $rzpConfigure();
            $refund = CoinPurchaseRefund::query()->findOrFail((int) $payload['refund_id']);
            $attempt();
            echo 'ok:'.app(RefundSettlementService::class)->failUnconfirmedRefund($refund, now()->subHours((int) $payload['hours']));
            break;
        case 'spotlight-cancel':
            $admin = AdminUser::query()->findOrFail((int) $payload['admin_id']);
            $booking = SpotlightBooking::query()->findOrFail((int) $payload['booking_id']);
            $attempt();
            app(SpotlightBookingService::class)->cancel($booking, $admin, (string) $payload['reason']);
            echo 'ok';
            break;
        case 'withdraw-cancel':
            $host = User::query()->findOrFail((int) $payload['host_id']);
            $attempt();
            app(HostWithdrawalService::class)->cancel($host, (int) $payload['withdrawal_id']);
            echo 'ok';
            break;
        case 'withdraw-settle':
            $withdrawal = WithdrawalRequest::query()->findOrFail((int) $payload['withdrawal_id']);
            $admin = AdminUser::query()->findOrFail((int) $payload['admin_id']);
            $attempt();
            app(WithdrawalReviewService::class)->settle(Request::create('/admin/withdrawals/x', 'PATCH'), $admin, $withdrawal, (string) $payload['to'], (string) $payload['reason'], isset($payload['reference']) ? (string) $payload['reference'] : null, paymentProofId: isset($payload['proof_id']) ? (int) $payload['proof_id'] : null);
            echo 'ok';
            break;
        case 'admin-adjust':
            $admin = AdminUser::query()->findOrFail((int) $payload['admin_id']);
            $account = WalletAccount::query()->findOrFail((int) $payload['wallet_id']);
            $attempt();
            $entry = app(WalletLedgerService::class)->adjust(Request::create('/admin/wallets/x', 'POST'), $admin, $account, (string) $payload['direction'], (int) $payload['units'], (string) $payload['key'], (string) $payload['reason']);
            echo 'ok:'.$entry->getKey();
            break;
        case 'call-history-clear':
            $member = User::query()->findOrFail((int) $payload['user_id']);
            $attempt();
            echo 'ok:'.app(CallService::class)->clearHistory($member, (int) $payload['up_to_id']);
            break;
        default:
            fwrite(STDERR, 'Unknown operation: '.$operation);
            exit(4);
    }
} catch (RzpInjectedFault) {
    echo 'injected-fault';
} catch (InsufficientWalletBalance) {
    echo 'insufficient';
} catch (CallException $exception) {
    // call-exception:<http status>:<error code or none>[:<cap limit>]
    echo 'call-exception:'.$exception->status.':'.($exception->extra['code'] ?? 'none').(isset($exception->extra['limit']) ? ':'.$exception->extra['limit'] : '');
} catch (OrderExpired) {
    echo 'order-expired';
} catch (ValidationException $exception) {
    if (($payload['outer_snapshot'] ?? false) === true && DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    $keys = array_keys($exception->errors());
    sort($keys);
    echo 'validation:'.implode(',', $keys);
} catch (HttpExceptionInterface $exception) {
    echo 'http:'.$exception->getStatusCode();
} catch (QueryException $exception) {
    $driverCode = (int) ($exception->errorInfo[1] ?? 0);
    if ($exception->getCode() === '40001' || $driverCode === 1213) {
        echo 'deadlock';
    } elseif ($driverCode === 1205) {
        echo 'lock-timeout';
    } else {
        fwrite(STDERR, get_class($exception).': '.$exception->getMessage());
        exit(1);
    }
} catch (Throwable $exception) {
    fwrite(STDERR, get_class($exception).': '.$exception->getMessage());
    exit(1);
}
