<?php

declare(strict_types=1);

namespace Tests\Feature\Concerns;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\CallSession;
use App\Models\HostCallPlan;
use App\Models\HostPayoutAccount;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\Wallet\HostEarningsCreditService;
use App\Services\Wallet\MemberWalletService;
use App\Services\Wallet\RevenueShareCalculator;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;

/**
 * Shared harness for MySQL financial race tests. Use it in a test class extending Tests\TestCase.
 *
 * The tests skip unless FINANCIAL_MYSQL_ENABLED=1, FINANCIAL_MYSQL_USER and a FINANCIAL_MYSQL_DATABASE matching
 * luvzy_financial_test_<12 hex> are set. The database is migrated once and NEVER reset between runs, so always create
 * fresh entities (fixtures below use unique slugs, channels and keys) and assert per-entity deltas, never global counts.
 *
 * Racing: race([[operation, payload], ...], ?beforeWait) starts one separate PHP process per entry (1 or 2), waits until
 * all are ready, releases them together, then returns their trimmed stdout tokens in worker order. See
 * tests/Support/FinancialMySqlWorker.php for operations and result tokens:
 *   debit {wallet_id,key,units=10}                         ok | insufficient
 *   chat-send {conversation_id,sender_id,body,key}         ok
 *   chat-buy {conversation_id,buyer_id,key,expected_coins?} ok
 *   call-settle {call_id}                                  ok:<status>:<billed_minutes>
 *   call-leave {call_id,uid,reason=1,left_at ISO8601 micro} ok
 *   earning-credit {host_id,paise,key}                     ok
 *   withdraw-create {host_id,amount,payout_account_id,key} ok:<withdrawal_id>
 *   withdraw-review {withdrawal_id,admin_id,to,reason}     ok
 * Failure tokens for any operation: insufficient | validation:<error keys> | http:<status> | deadlock | lock-timeout.
 * Unexpected exceptions fail the test with the worker's stderr.
 *
 * Holding a lock while workers run: holdingRowLock($table, $id, fn () => ...) opens a transaction, locks the row
 * FOR UPDATE and commits afterwards. Combine it with race() by calling race() inside the callback and releasing the
 * lock from the beforeWait callable via waitForAttempts(), e.g.
 *   $this->race($workers, function (string $barrier, array $processes) { $this->waitForAttempts($barrier, [0, 1], $processes); });
 * waitForAttempts() waits for every attempt-N file, sleeps ~200ms and asserts every process is still blocked (running).
 * Keep any lock hold well under 5s. Workers run with the null queue (no jobs rows), a fake Agora app id and no network.
 *
 * Fixtures (all create fresh rows): plan, boy, girl, ongoingCall, endedCall, payoutAccount, seedReceivable, admin,
 * expectedHostPaise. Queue::fake() and agora.app_id=null are applied in the test process.
 */
trait FinancialMySqlHarness
{
    private static bool $financialSeeded = false;

    protected function setUpFinancialMySqlHarness(): void
    {
        $database = getenv('FINANCIAL_MYSQL_DATABASE');
        if (getenv('FINANCIAL_MYSQL_ENABLED') !== '1' || ! is_string($database) || ! preg_match('/\Aluvzy_financial_test_[a-f0-9]{12}\z/', $database) || getenv('FINANCIAL_MYSQL_USER') === false) {
            $this->markTestSkipped('Explicit isolated MySQL test database and credentials are required.');
        }
        config(['database.connections.mysql.host' => '127.0.0.1', 'database.connections.mysql.port' => 3306,
            'database.connections.mysql.database' => $database, 'database.connections.mysql.username' => getenv('FINANCIAL_MYSQL_USER'),
            'database.connections.mysql.password' => getenv('FINANCIAL_MYSQL_PASSWORD') ?: '', 'database.connections.mysql.url' => null,
            'database.default' => 'mysql']);
        DB::purge('mysql');
        Queue::fake();
        config(['agora.app_id' => null]);
        // Idempotent (only inserts missing settings); needed for the coin value used by calls, chat packs and earnings.
        $this->seed(CoinRevenueSettingsSeeder::class);
    }

    /**
     * @param  list<array{0: string, 1: array<string, mixed>}>  $workers  [operation, payload] per process (1 or 2)
     * @param  (callable(string, list<Process>): void)|null  $beforeWait  runs after the start signal; gets barrier dir and processes
     * @return list<string> trimmed stdout of each worker, in order
     */
    protected function race(array $workers, ?callable $beforeWait = null): array
    {
        $count = count($workers);
        $this->assertGreaterThanOrEqual(1, $count, 'race() needs a worker.');
        $this->assertLessThanOrEqual(6, $count, 'race() supports up to six workers.');
        $barrier = sys_get_temp_dir().'/luvzy-financial-mysql-'.bin2hex(random_bytes(8));
        mkdir($barrier, 0700);
        $env = ['FINANCIAL_MYSQL_ENABLED' => '1', 'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql',
            'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306', 'DB_DATABASE' => getenv('FINANCIAL_MYSQL_DATABASE'),
            'DB_USERNAME' => getenv('FINANCIAL_MYSQL_USER'), 'DB_PASSWORD' => getenv('FINANCIAL_MYSQL_PASSWORD') ?: '', 'DB_URL' => '',
            'QUEUE_CONNECTION' => 'null', 'BROADCAST_CONNECTION' => 'null', 'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array',
            'SESSION_DRIVER' => 'array', 'AGORA_APP_ID' => '', 'AGORA_PAID_ENFORCEMENT_VERIFIED' => 'false',
            'AGORA_REST_BASE_URL' => 'http://127.0.0.1:9'];
        $processes = [];
        try {
            foreach ($workers as $index => [$operation, $payload]) {
                file_put_contents($barrier.'/payload-'.$index.'.json', json_encode($payload, JSON_THROW_ON_ERROR));
                $process = new Process([PHP_BINARY, base_path('tests/Support/FinancialMySqlWorker.php'), $operation, $barrier, (string) $index], base_path(), $env, null, 30);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 20;
            while (! $this->allFiles($barrier, 'ready', range(0, $count - 1)) && microtime(true) < $deadline) {
                usleep(10000);
            }
            foreach (range(0, $count - 1) as $index) {
                $this->assertFileExists($barrier.'/ready-'.$index);
            }
            touch($barrier.'/start');
            if ($beforeWait !== null) {
                $beforeWait($barrier, $processes);
            }
            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $results[] = trim($process->getOutput());
            }

            return $results;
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

    /** Hold `SELECT ... FOR UPDATE` on one row in an open transaction while $inside runs, then commit. */
    protected function holdingRowLock(string $table, int $id, callable $inside): mixed
    {
        DB::beginTransaction();
        try {
            DB::table($table)->where('id', $id)->lockForUpdate()->first();
            $result = $inside();
            DB::commit();

            return $result;
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
    }

    /**
     * Race workers while the parent holds `SELECT ... FOR UPDATE` on one row. Once every worker wrote its attempt marker
     * (and is proven still blocked, plus a short grace so each reached the lock), $whileBlocked runs in the parent
     * inside the same transaction (e.g. credit earnings), then the transaction commits and releases the lock.
     * Unlike holdingRowLock(), the lock is released from inside race(), so the workers can finish and race() can return.
     *
     * @param  list<array{0: string, 1: array<string, mixed>}>  $workers
     * @param  (callable(): void)|null  $whileBlocked
     * @param  array<string, mixed>|null  $lockBy  lock by these columns instead of the id. Pass the exact predicate the
     *                                             service uses (e.g. user_id + asset_type for a wallet): locking by id and
     *                                             then re-locking by a secondary index from the parent can deadlock.
     * @return list<string> trimmed stdout of each worker, in order
     */
    protected function raceHoldingRowLock(string $table, int $id, array $workers, ?callable $whileBlocked = null, ?array $lockBy = null): array
    {
        DB::beginTransaction();
        try {
            DB::table($table)->where($lockBy ?? ['id' => $id])->lockForUpdate()->first();
            $indexes = array_keys($workers);
            $results = $this->race($workers, function (string $barrier, array $processes) use ($indexes, $whileBlocked): void {
                $this->waitForAttempts($barrier, $indexes, $processes);
                usleep(400000);
                if ($whileBlocked !== null) {
                    $whileBlocked();
                }
                DB::commit();
            });

            return $results;
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
    }

    /**
     * Wait (up to 10s) until every listed worker wrote attempt-N, give blocked workers ~200ms to prove they wait,
     * then assert the processes are still running.
     *
     * @param  list<int>  $indexes
     * @param  list<Process>  $processes
     */
    protected function waitForAttempts(string $barrier, array $indexes, array $processes = []): void
    {
        $deadline = microtime(true) + 10;
        while (! $this->allFiles($barrier, 'attempt', $indexes) && microtime(true) < $deadline) {
            usleep(10000);
        }
        foreach ($indexes as $index) {
            $this->assertFileExists($barrier.'/attempt-'.$index);
        }
        usleep(200000);
        foreach ($indexes as $index) {
            if (isset($processes[$index])) {
                $this->assertTrue($processes[$index]->isRunning(), 'Worker '.$index.' must wait for the held lock.');
            }
        }
    }

    /** @param list<int> $indexes */
    private function allFiles(string $barrier, string $prefix, array $indexes): bool
    {
        foreach ($indexes as $index) {
            if (! is_file($barrier.'/'.$prefix.'-'.$index)) {
                return false;
            }
        }

        return true;
    }

    // ---- Fixtures -------------------------------------------------------------------------------------------------

    /** A fresh, active host plan with a unique slug (never the shared seeded plans). */
    protected function plan(int $chatLimit = 20, int $chatCoins = 10, int $videoRate = 40, string $commission = '30.00'): HostCallPlan
    {
        $token = bin2hex(random_bytes(6));

        return HostCallPlan::query()->create([
            'name' => 'Fin '.$token, 'slug' => 'fin-'.$token, 'description' => 'Synthetic financial test plan.',
            'chat_message_limit' => $chatLimit, 'chat_coins_per_package' => $chatCoins,
            'audio_coins_per_minute' => intdiv($videoRate, 2), 'video_coins_per_minute' => $videoRate,
            'commission_percentage' => $commission, 'is_active' => true, 'is_default' => false, 'sort_order' => 999,
        ]);
    }

    protected function boy(int $coins = 0): User
    {
        $user = $this->financialPerson('boy');
        if ($coins > 0) {
            WalletAccount::query()->forceCreate(['user_id' => $user->id, 'asset_type' => 'coins', 'unit_code' => 'COIN', 'is_active' => true, 'balance_units' => $coins]);
        }

        return $user;
    }

    /** A verified, online, paid host on the given plan who accepted the current Host Terms. */
    protected function girl(int $planId): User
    {
        return $this->financialPerson('girl', [
            'presence_status' => 'online', 'audio_call_enabled' => true, 'video_call_enabled' => true,
            'profile_image_path' => 'profiles/test-host.jpg', 'is_paid_host' => true, 'host_call_plan_id' => $planId,
        ])->fresh(['profile', 'hostCallPlan']);
    }

    /** Host paise for one video minute at the seeded coin value (0.2 INR) and given rate/commission. */
    protected function expectedHostPaise(int $rate = 40, string $commission = '30.00', int $coinValueMicroInr = 200000): int
    {
        return app(RevenueShareCalculator::class)->split($rate, $commission, $coinValueMicroInr)->hostPaise;
    }

    /**
     * An ongoing billable video call answered $answeredAgoSec ago (real wall clock) with minutes 1..$chargedMinutes
     * already charged through the real services (ledger rows, wallets, call counters, funded_until). Participants'
     * last-seen is now, so the call is not stale. The caller wallet must hold enough coins for those minutes.
     */
    protected function ongoingCall(User $boy, User $girl, int $answeredAgoSec = 70, int $chargedMinutes = 1): CallSession
    {
        $plan = $girl->hostCallPlan;
        $rate = (int) $plan->video_coins_per_minute;
        $answeredAt = now()->toImmutable()->subSeconds($answeredAgoSec);
        $token = bin2hex(random_bytes(8));
        $call = CallSession::query()->forceCreate([
            'caller_id' => $boy->id, 'callee_id' => $girl->id, 'type' => 'video', 'mode' => 'direct', 'status' => CallSession::STATUS_ONGOING,
            'channel_name' => 'fin-'.$token, 'idempotency_key' => 'fin-'.$token, 'rate_coins_per_minute' => $rate, 'is_billable' => true,
            'commission_percentage' => $plan->commission_percentage, 'coin_value_micro_inr' => 200000, 'host_call_plan_id' => $plan->id,
            'billed_minutes' => 0, 'coins_charged' => 0, 'host_earnings_paise' => 0,
            'answered_at' => $answeredAt, 'caller_last_seen_at' => now()->toImmutable(), 'callee_last_seen_at' => now()->toImmutable(),
        ]);

        $wallets = app(MemberWalletService::class);
        $paise = $this->expectedHostPaise($rate, (string) $plan->commission_percentage);
        for ($minute = 1; $minute <= $chargedMinutes; $minute++) {
            $key = "call:{$call->id}:minute:{$minute}";
            $wallets->debit($wallets->coinWallet($boy->id), $rate, $key, 'call_minute', (string) $call->id, "Video call minute {$minute}");
            app(HostEarningsCreditService::class)->credit($girl->id, $paise, $key.':earning', 'call_minute_earning', (string) $call->id, "Video call minute {$minute} host share");
        }
        $call->forceFill([
            'billed_minutes' => $chargedMinutes, 'coins_charged' => $rate * $chargedMinutes, 'host_earnings_paise' => $paise * $chargedMinutes,
            'funded_until' => $chargedMinutes > 0 ? $answeredAt->addSeconds($chargedMinutes * 60) : null,
        ])->save();

        return $call->fresh();
    }

    /** Like ongoingCall(), then marked ended at the funded horizon minus 30s (inside the last charged minute). */
    protected function endedCall(User $boy, User $girl, int $answeredAgoSec = 300, int $chargedMinutes = 2): CallSession
    {
        $call = $this->ongoingCall($boy, $girl, $answeredAgoSec, $chargedMinutes);
        $call->forceFill([
            'status' => CallSession::STATUS_ENDED, 'end_reason' => 'hangup',
            'ended_at' => $call->funded_until?->subSeconds(30) ?? $call->answered_at, 'ended_by_user_id' => $boy->id,
        ])->save();

        return $call->fresh();
    }

    /** A verified payout account (verification is not mass-assignable, so it is set explicitly). */
    protected function payoutAccount(User $host): HostPayoutAccount
    {
        $account = HostPayoutAccount::query()->create([
            'user_id' => $host->id, 'account_holder_name' => 'Synthetic Host', 'bank_name' => 'Test Bank',
            'account_number' => '1234567890'.random_int(1000, 9999), 'account_number_last4' => '0000', 'ifsc_code' => 'TEST0000001',
        ]);
        $account->forceFill(['verification_status' => 'verified', 'verified_at' => now()])->save();

        return $account->fresh();
    }

    /**
     * Create an outstanding call-earning receivable of $paise for the host, backed by a fresh ended call that charged no
     * minutes (so the host's earnings wallet is NOT credited; seeding never changes her balance and never collects).
     */
    protected function seedReceivable(User $host, int $paise): void
    {
        $call = $this->endedCall($this->boy(), $host, 300, 0);
        DB::table('call_minute_reversals')->insert([
            'call_session_id' => $call->id, 'host_user_id' => $host->id, 'minute' => 1, 'coins' => 40,
            'host_paise' => $paise, 'receivable_paise' => $paise, 'recovered_paise' => 0, 'created_at' => now(),
        ]);
    }

    /** A fresh active admin holding an existing role slug (e.g. finance-manager, operations-admin, super-admin). */
    protected function admin(string $roleSlug = 'finance-manager'): AdminUser
    {
        if (! self::$financialSeeded) {
            $this->seed(AdminAccessSeeder::class);
            self::$financialSeeded = true;
        }
        $admin = AdminUser::query()->create([
            'name' => 'Fin Admin', 'email' => 'fin-'.bin2hex(random_bytes(6)).'@finance.example.test', 'password' => Hash::make(bin2hex(random_bytes(8))),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));

        return $admin;
    }

    /** @param array<string, mixed> $attributes */
    private function financialPerson(string $role, array $attributes = []): User
    {
        // The factory email is unique per process only; the isolated MySQL database is never reset between runs.
        $email = ['email' => 'fin-'.bin2hex(random_bytes(8)).'@example.test'];
        $user = $role === 'girl' ? User::factory()->acceptedHostTerms()->create($email) : User::factory()->create($email);
        $user->forceFill(array_merge(['status' => 'active', 'is_verified' => true], $attributes))->save();
        $user->profile()->create(['account_type' => $role, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user->fresh(['profile']);
    }
}
