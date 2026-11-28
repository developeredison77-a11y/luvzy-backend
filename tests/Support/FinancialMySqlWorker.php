<?php

declare(strict_types=1);

use App\Models\WalletAccount;
use App\Services\Wallet\InsufficientWalletBalance;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $walletId, $key, $barrier, $worker] = $argv;
if (getenv('FINANCIAL_MYSQL_ENABLED') !== '1' || ! preg_match('/\Aluvzy_financial_test_[a-f0-9]{12}\z/', (string) getenv('DB_DATABASE')) || getenv('DB_HOST') !== '127.0.0.1') {
    exit(2);
}
file_put_contents($barrier.'/ready-'.$worker, 'ready');
$deadline = microtime(true) + 20;
while (! is_file($barrier.'/start')) {
    if (microtime(true) > $deadline) {
        exit(3);
    }
    usleep(10000);
}
try {
    $wallet = WalletAccount::query()->findOrFail((int) $walletId);
    file_put_contents($barrier.'/attempt-'.$worker, 'attempt');
    app(MemberWalletService::class)->debit($wallet, 10, $key, 'financial_mysql_test', $key, 'Synthetic concurrent debit');
    echo 'ok';
} catch (InsufficientWalletBalance $exception) {
    echo 'insufficient';
} catch (Throwable $exception) {
    fwrite(STDERR, get_class($exception).': '.$exception->getMessage());
    exit(1);
}
