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
use App\Models\CallSession;
use App\Models\ChatConversation;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WithdrawalRequest;
use App\Services\Admin\WithdrawalReviewService;
use App\Services\Calls\CallBillingService;
use App\Services\Calls\CallService;
use App\Services\ChatMessagingService;
use App\Services\HostWithdrawalService;
use App\Services\Wallet\HostEarningsCreditService;
use App\Services\Wallet\InsufficientWalletBalance;
use App\Services\Wallet\MemberWalletService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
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

$attempt = static fn () => file_put_contents($barrier.'/attempt-'.$worker, 'attempt');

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
            echo 'ok';
            break;
        case 'chat-buy':
            $conversation = ChatConversation::query()->findOrFail((int) $payload['conversation_id']);
            $buyer = User::query()->findOrFail((int) $payload['buyer_id']);
            $attempt();
            app(ChatMessagingService::class)->purchaseExtension($conversation, $buyer, (string) $payload['key'], isset($payload['expected_coins']) ? (int) $payload['expected_coins'] : null);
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
            app(WithdrawalReviewService::class)->transition(Request::create('/admin/withdrawals/x', 'PATCH'), $admin, $withdrawal, (string) $payload['to'], (string) $payload['reason']);
            echo 'ok';
            break;
        default:
            fwrite(STDERR, 'Unknown operation: '.$operation);
            exit(4);
    }
} catch (InsufficientWalletBalance) {
    echo 'insufficient';
} catch (ValidationException $exception) {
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
