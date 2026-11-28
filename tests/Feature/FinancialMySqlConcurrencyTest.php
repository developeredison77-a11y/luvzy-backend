<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Run only against an explicitly provisioned, migrated, synthetic local MySQL database. */
final class FinancialMySqlConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $database = getenv('FINANCIAL_MYSQL_DATABASE');
        if (getenv('FINANCIAL_MYSQL_ENABLED') !== '1' || ! is_string($database) || ! preg_match('/\Aluvzy_financial_test_[a-f0-9]{12}\z/', $database) || getenv('FINANCIAL_MYSQL_USER') === false) {
            $this->markTestSkipped('Explicit isolated MySQL test database and credentials are required.');
        }
        config(['database.connections.mysql.host' => '127.0.0.1', 'database.connections.mysql.port' => 3306,
            'database.connections.mysql.database' => $database, 'database.connections.mysql.username' => getenv('FINANCIAL_MYSQL_USER'),
            'database.connections.mysql.password' => getenv('FINANCIAL_MYSQL_PASSWORD') ?: '', 'database.connections.mysql.url' => null,
            'database.default' => 'mysql']);
        DB::purge('mysql');
    }

    public function test_concurrent_debits_cannot_overdraw_wallet(): void
    {
        $wallet = app(MemberWalletService::class)->coinWallet(User::factory()->create(['email' => 'fin-'.bin2hex(random_bytes(8)).'@example.test']));
        $wallet->forceFill(['balance_units' => 10])->save();
        $prefix = 'mysql-'.bin2hex(random_bytes(8));
        $results = $this->race((int) $wallet->id, [$prefix.'-1', $prefix.'-2']);
        sort($results);
        $this->assertSame(['insufficient', 'ok'], $results);
        $this->assertSame(0, (int) $wallet->fresh()->balance_units);
        $this->assertSame(1, WalletLedgerEntry::query()->where('wallet_account_id', $wallet->id)->count());
    }

    public function test_concurrent_duplicate_debit_is_applied_once(): void
    {
        $wallet = app(MemberWalletService::class)->coinWallet(User::factory()->create(['email' => 'fin-'.bin2hex(random_bytes(8)).'@example.test']));
        $wallet->forceFill(['balance_units' => 20])->save();
        $key = 'mysql-'.bin2hex(random_bytes(8));
        $this->assertSame(['ok', 'ok'], $this->race((int) $wallet->id, [$key, $key]));
        $this->assertSame(10, (int) $wallet->fresh()->balance_units);
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', $key)->count());
    }

    public function test_outer_transaction_rollback_reverts_wallet_and_ledger(): void
    {
        $service = app(MemberWalletService::class);
        $wallet = $service->coinWallet(User::factory()->create(['email' => 'fin-'.bin2hex(random_bytes(8)).'@example.test']));
        $wallet->forceFill(['balance_units' => 20])->save();
        $key = 'mysql-'.bin2hex(random_bytes(8));
        try {
            DB::transaction(function () use ($service, $wallet, $key): void {
                $service->debit($wallet, 10, $key, 'financial_mysql_test', $key, 'Synthetic rollback');
                throw new \RuntimeException('Synthetic failure');
            });
            $this->fail('Expected synthetic failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Synthetic failure', $exception->getMessage());
        }
        $this->assertSame(20, (int) $wallet->fresh()->balance_units);
        $this->assertSame(0, WalletLedgerEntry::query()->where('idempotency_key', $key)->count());
    }

    public function test_wallet_row_lock_blocks_two_independent_debits_until_commit(): void
    {
        $wallet = app(MemberWalletService::class)->coinWallet(User::factory()->create(['email' => 'fin-'.bin2hex(random_bytes(8)).'@example.test']));
        $wallet->forceFill(['balance_units' => 10])->save();
        $prefix = 'mysql-'.bin2hex(random_bytes(8));

        DB::beginTransaction();
        try {
            DB::table('wallet_accounts')->where('id', $wallet->id)->lockForUpdate()->first();
            $results = $this->race((int) $wallet->id, [$prefix.'-1', $prefix.'-2'], function (string $barrier, array $processes) use ($wallet): void {
                $deadline = microtime(true) + 10;
                while ((! is_file($barrier.'/attempt-0') || ! is_file($barrier.'/attempt-1')) && microtime(true) < $deadline) {
                    usleep(10000);
                }
                $this->assertFileExists($barrier.'/attempt-0');
                $this->assertFileExists($barrier.'/attempt-1');
                usleep(100000);
                $this->assertTrue($processes[0]->isRunning(), 'First debit must wait for the held wallet row lock.');
                $this->assertTrue($processes[1]->isRunning(), 'Second debit must wait for the held wallet row lock.');
                $this->assertSame(10, (int) $wallet->balance_units);
                DB::commit();
            });
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }

        sort($results);
        $this->assertSame(['insufficient', 'ok'], $results);
        $this->assertSame(0, (int) $wallet->fresh()->balance_units);
        $this->assertSame(1, WalletLedgerEntry::query()->where('wallet_account_id', $wallet->id)->count());
    }

    /** @param array{string, string} $keys @return array{string, string} */
    private function race(int $walletId, array $keys, ?callable $beforeWait = null): array
    {
        $barrier = sys_get_temp_dir().'/luvzy-financial-mysql-'.bin2hex(random_bytes(8));
        mkdir($barrier, 0700);
        $env = ['FINANCIAL_MYSQL_ENABLED' => '1', 'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql',
            'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306', 'DB_DATABASE' => getenv('FINANCIAL_MYSQL_DATABASE'),
            'DB_USERNAME' => getenv('FINANCIAL_MYSQL_USER'), 'DB_PASSWORD' => getenv('FINANCIAL_MYSQL_PASSWORD') ?: '', 'DB_URL' => ''];
        $processes = [];
        try {
            foreach ($keys as $index => $key) {
                $process = new Process([PHP_BINARY, base_path('tests/Support/FinancialMySqlWorker.php'), (string) $walletId, $key, $barrier, (string) $index], base_path(), $env, null, 30);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 20;
            while ((! is_file($barrier.'/ready-0') || ! is_file($barrier.'/ready-1')) && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertFileExists($barrier.'/ready-0');
            $this->assertFileExists($barrier.'/ready-1');
            touch($barrier.'/start');
            if ($beforeWait !== null) {
                $beforeWait($barrier, $processes);
            }
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            }

            return [$processes[0]->getOutput(), $processes[1]->getOutput()];
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
            foreach (glob($barrier.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($barrier);
        }
    }
}
