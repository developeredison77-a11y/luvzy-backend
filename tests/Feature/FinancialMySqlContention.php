<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * Deterministic contention for the MySQL financial race tests (use together with Concerns\FinancialMySqlHarness).
 *
 * race() only starts processes together and hopes they overlap. This builds the overlap on purpose, with no sleeps inside
 * product code or fakes:
 *
 *  1. Gate. The coordinator holds MySQL advisory lock `rzp_barrier_<run>_<stage>` on its own connection. Every worker parks in
 *     GET_LOCK(<gate>) right before the critical service call (see FinancialMySqlWorker). The coordinator reads the
 *     processlist and proceeds only when every worker of the stage is parked there, so "all workers are at the critical
 *     call" is observed, not assumed. Several stages release workers one at a time, which fixes the order they ARRIVE in.
 *  2. Hold. While the workers are parked the coordinator opens a transaction and takes SELECT ... FOR UPDATE on the row
 *     every worker needs (normally the wallet row, by the exact predicate the services use). After the gate opens, the
 *     workers can only queue behind that lock.
 *  3. Proof of a lock wait. The test user has no PROCESS privilege, so INNODB_TRX / data_lock_waits are unavailable. Instead
 *     the coordinator samples the processlist: one of THIS run's worker connections (ids published by the workers) whose current statement has run for 1s or more
 *     (the TIME column restarts per statement) is blocked: an indexed statement on this tiny database never takes that long
 *     unless it waits on a lock. Each
 *     worker also reports the time of its slowest successful statement (gate wait excluded). A statement that deadlocks
 *     is absent from that report, so continuous observation of the same worker statement also proves its wait.
 *     The lock is released only after the expected number of blocked workers was observed, so contention is guaranteed.
 *
 * Observed numbers are appended to <tmp>/luvzy-financial-contention.log (one line per run).
 */
trait FinancialMySqlContention
{
    /** @var list<\stdClass> */
    private array $contentionRuns = [];

    protected function tearDownFinancialMySqlContention(): void
    {
        foreach ($this->contentionRuns as $run) {
            $this->abandon($run);
        }
        $this->contentionRuns = [];
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }

    /**
     * Start workers and park them at their gate. $stageOf[i] is the release stage of worker i (default: all in stage 0).
     * Returns once every worker is ready; it does NOT wait for the gate (see waitParked()).
     *
     * @param  list<array{0: string, 1: array<string, mixed>}>  $workers
     * @param  list<int>|null  $stageOf
     */
    protected function launch(array $workers, ?array $stageOf = null, string $label = 'run'): \stdClass
    {
        $stageOf ??= array_fill(0, count($workers), 0);
        $run = new \stdClass;
        $run->label = $label;
        $run->tag = bin2hex(random_bytes(6));
        $run->database = (string) getenv('FINANCIAL_MYSQL_DATABASE');
        $run->stageOf = $stageOf;
        $run->processes = [];
        $run->maxStuck = 0;
        $run->blockedInfo = [];
        $run->stuckStatements = [];
        $run->verifiedWaitMs = [];
        $run->stages = array_values(array_unique($stageOf));
        sort($run->stages);
        $run->released = [];
        $run->started = microtime(true);
        $this->contentionRuns[] = $run;

        config(['database.connections.fin_gate' => config('database.connections.mysql')]);
        DB::purge('fin_gate');
        $run->conn = DB::connection('fin_gate');
        $run->gates = [];
        foreach ($run->stages as $stage) {
            $run->gates[$stage] = 'rzp_barrier_'.$run->tag.'_'.$stage;
            $this->assertSame(1, (int) $run->conn->selectOne("SELECT GET_LOCK('{$run->gates[$stage]}', 5) AS got")->got, 'Coordinator must own the gate.');
        }

        $run->barrier = sys_get_temp_dir().'/luvzy-financial-mysql-'.bin2hex(random_bytes(8));
        mkdir($run->barrier, 0700);
        $env = ['FINANCIAL_MYSQL_ENABLED' => '1', 'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql',
            'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306', 'DB_DATABASE' => getenv('FINANCIAL_MYSQL_DATABASE'),
            'DB_USERNAME' => getenv('FINANCIAL_MYSQL_USER'), 'DB_PASSWORD' => getenv('FINANCIAL_MYSQL_PASSWORD') ?: '', 'DB_URL' => '',
            'QUEUE_CONNECTION' => 'null', 'BROADCAST_CONNECTION' => 'null', 'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array',
            'SESSION_DRIVER' => 'array', 'AGORA_APP_ID' => '', 'AGORA_PAID_ENFORCEMENT_VERIFIED' => 'false',
            'AGORA_REST_BASE_URL' => 'http://127.0.0.1:9'];
        foreach ($workers as $index => [$operation, $payload]) {
            $payload['gate'] = $run->gates[$stageOf[$index]];
            file_put_contents($run->barrier.'/payload-'.$index.'.json', json_encode($payload, JSON_THROW_ON_ERROR));
            $process = new Process([PHP_BINARY, base_path('tests/Support/FinancialMySqlWorker.php'), $operation, $run->barrier, (string) $index], base_path(), $env, null, 90);
            $process->start();
            $run->processes[$index] = $process;
        }
        $deadline = microtime(true) + 25;
        while (! $this->markers($run, 'ready') && microtime(true) < $deadline) {
            usleep(10000);
        }
        foreach (array_keys($workers) as $index) {
            $this->assertFileExists($run->barrier.'/ready-'.$index, $this->stderrOf($run));
        }
        touch($run->barrier.'/start');

        return $run;
    }

    /** Wait until every worker of the stage sits in GET_LOCK(<its gate>) (read from the processlist). */
    protected function waitParked(\stdClass $run, int $stage = 0): void
    {
        $expected = count(array_filter($run->stageOf, fn (int $s): bool => $s === $stage));
        $deadline = microtime(true) + 25;
        $parked = 0;
        do {
            $parked = (int) $run->conn->selectOne(
                "SELECT COUNT(*) AS c FROM information_schema.PROCESSLIST WHERE DB = ? AND ID <> CONNECTION_ID() AND COMMAND IN ('Query', 'Execute') AND STATE = 'User lock' AND INFO LIKE ?",
                [$run->database, "%GET_LOCK('{$run->gates[$stage]}'%"],
            )->c;
            if ($parked === $expected) {
                return;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        $this->fail("Only {$parked}/{$expected} workers parked at gate {$stage}. ".$this->stderrOf($run));
    }

    /** Open a stage's gate: its parked workers proceed into the service call together. */
    protected function release(\stdClass $run, int $stage = 0): void
    {
        $this->assertSame(1, (int) $run->conn->selectOne("SELECT RELEASE_LOCK('{$run->gates[$stage]}') AS released")->released);
        $run->released[$stage] = microtime(true);
    }

    /**
     * Take SELECT ... FOR UPDATE on one row in a transaction on the main connection; commit() it via commitHold().
     *
     * @param  array<string, mixed>  $where
     */
    protected function holdRow(string $table, array $where): void
    {
        $this->assertSame(0, DB::transactionLevel());
        DB::beginTransaction();
        $this->assertNotNull(DB::table($table)->where($where)->lockForUpdate()->first(), 'The row to hold must exist.');
    }

    protected function commitHold(): void
    {
        DB::commit();
    }

    /**
     * Wait until at least $expected workers have been blocked (one statement running for 1s or more) at the same
     * time, with every process still alive. Records the maximum observed.
     */
    protected function waitBlocked(\stdClass $run, int $expected, float $timeout = 12.0): int
    {
        $deadline = microtime(true) + $timeout;
        $observed = [];
        do {
            $stuck = $this->stuckNow($run);
            $run->maxStuck = max($run->maxStuck, $stuck);
            $now = microtime(true);
            foreach ($observed as $id => $observation) {
                if (($run->stuckStatements[$id] ?? null) !== $observation['sql']) {
                    unset($observed[$id]);
                }
            }
            foreach ($run->stuckStatements as $id => $sql) {
                $observed[$id] ??= ['sql' => $sql, 'since' => $now];
            }
            $confirmed = 0;
            foreach ($observed as $id => $observation) {
                $elapsedMs = ($now - $observation['since']) * 1000;
                if ($elapsedMs >= 400) {
                    $run->verifiedWaitMs[$id] = max($run->verifiedWaitMs[$id] ?? 0, $elapsedMs);
                    $confirmed++;
                }
            }
            if ($confirmed >= $expected) {
                return $stuck;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        $this->fail("Expected {$expected} blocked workers, observed at most {$run->maxStuck}. ".$this->stderrOf($run));
    }

    /**
     * Number of worker statements that have been executing the SAME command for a full second or more. The processlist TIME
     * column restarts with every statement, so TIME >= 1 means one single statement has not finished in 1s: on this tiny
     * database that is a lock wait, never normal work.
     */
    protected function stuckNow(\stdClass $run): int
    {
        $ids = [];
        foreach (array_keys($run->processes) as $index) {
            $file = $run->barrier.'/connid-'.$index;
            if (is_file($file) && (int) file_get_contents($file) > 0) {
                $ids[] = (int) file_get_contents($file);
            }
        }
        if ($ids === []) {
            $run->stuckStatements = [];

            return 0;
        }
        $list = implode(',', $ids);
        $rows = $run->conn->select(
            "SELECT ID AS id, INFO AS info FROM information_schema.PROCESSLIST WHERE DB = ? AND ID IN ({$list}) AND COMMAND IN ('Query', 'Execute') AND STATE <> 'User lock' AND TIME >= 1 AND INFO IS NOT NULL AND INFO NOT LIKE '%GET_LOCK(%' AND INFO NOT LIKE '%information_schema.PROCESSLIST%'",
            [$run->database],
        );
        $run->stuckStatements = [];
        foreach ($rows as $row) {
            $run->blockedInfo[(int) $row->id] = substr((string) $row->info, 0, 90);
            $run->stuckStatements[(int) $row->id] = (string) $row->info;
        }

        return count($rows);
    }

    /** True while the worker process is still running (it never finished while the lock is held). */
    protected function running(\stdClass $run, int $index): bool
    {
        return $run->processes[$index]->isRunning();
    }

    protected function waitExit(\stdClass $run, int $index, float $timeout = 20.0): void
    {
        $deadline = microtime(true) + $timeout;
        while ($run->processes[$index]->isRunning() && microtime(true) < $deadline) {
            usleep(10000);
        }
        $this->assertFalse($run->processes[$index]->isRunning(), 'Worker '.$index.' should have finished. '.$this->stderrOf($run));
    }

    /**
     * Wait for every worker, return their results and clean up.
     *
     * @param  list<int>  $blockedWorkers  workers that must have a proven lock wait of at least 250ms
     * @param  list<int>  $allowedExitCodes  non-zero exit codes that are expected (crash tests)
     * @return array{results: list<string>, codes: list<int|null>, lockMs: list<float>, maxStuck: int}
     */
    protected function finish(\stdClass $run, array $blockedWorkers = [], array $allowedExitCodes = []): array
    {
        $results = $codes = $lockMs = [];
        foreach ($run->processes as $index => $process) {
            $process->wait();
            $code = $process->getExitCode();
            $codes[$index] = $code;
            $this->assertTrue($code === 0 || in_array($code, $allowedExitCodes, true), 'Worker '.$index.' exit '.var_export($code, true).': '.$process->getErrorOutput());
            $results[$index] = trim($process->getOutput());
            $file = $run->barrier.'/lockms-'.$index;
            $lockMs[$index] = is_file($file) ? (float) file_get_contents($file) : 0.0;
        }
        $this->evidence($run, ['results' => $results, 'lockMs' => $lockMs, 'blockedSeen' => $run->blockedInfo ?? [], 'verifiedWaitMs' => $run->verifiedWaitMs]);
        foreach ($blockedWorkers as $index) {
            $id = (int) file_get_contents($run->barrier.'/connid-'.$index);
            $waitMs = max($lockMs[$index], $run->verifiedWaitMs[$id] ?? 0);
            $this->assertGreaterThanOrEqual(250.0, $waitMs, "Worker {$index} must have waited on a row lock (observed {$waitMs}ms).");
        }
        $this->abandon($run);

        return ['results' => $results, 'codes' => $codes, 'lockMs' => $lockMs, 'maxStuck' => $run->maxStuck];
    }

    /** Stop leftovers, free the gate connection and remove the barrier directory. Idempotent. */
    protected function abandon(\stdClass $run): void
    {
        foreach ($run->processes as $process) {
            if ($process->isRunning()) {
                $process->stop(1);
            }
        }
        if (isset($run->conn)) {
            try {
                $run->conn->disconnect();
            } catch (\Throwable) {
            }
            DB::purge('fin_gate');
            unset($run->conn);
        }
        if (isset($run->barrier) && is_dir($run->barrier)) {
            foreach (glob($run->barrier.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($run->barrier);
        }
    }

    /** @param array<string, mixed> $extra */
    protected function evidence(\stdClass $run, array $extra = []): void
    {
        $line = date('c').' '.$this->name().' '.$run->label.' maxBlocked='.$run->maxStuck.' '.json_encode($extra).PHP_EOL;
        @file_put_contents(sys_get_temp_dir().'/luvzy-financial-contention.log', $line, FILE_APPEND | LOCK_EX);
    }

    /** @param  list<int>|null  $indexes */
    private function markers(\stdClass $run, string $prefix): bool
    {
        foreach (array_keys($run->processes) as $index) {
            if (! is_file($run->barrier.'/'.$prefix.'-'.$index)) {
                return false;
            }
        }

        return true;
    }

    protected function stderrOf(\stdClass $run): string
    {
        $text = '';
        foreach ($run->processes as $index => $process) {
            $text .= $process->isRunning() ? '' : "[worker {$index}: ".$process->getErrorOutput().']';
        }

        return $text;
    }

    // ---- ledger assertions --------------------------------------------------------------------------------------

    /**
     * The wallet's ledger must replay to the stored balance: entries in id order chain through balance_after, no entry
     * overdraws, opening + credits - debits equals the balance, and the balance is never negative. $opening is a balance
     * the fixture seeded straight into the wallet row without a ledger entry (boy($coins)).
     */
    protected function assertWalletConserved(User $user, int $expectedBalance, string $asset = 'coins', int $opening = 0): void
    {
        $wallet = WalletAccount::query()->where('user_id', $user->id)->where('asset_type', $asset)->firstOrFail();
        $running = $opening;
        foreach (WalletLedgerEntry::query()->where('wallet_account_id', $wallet->id)->orderBy('id')->get() as $entry) {
            $running += $entry->direction === 'credit' ? (int) $entry->units : -(int) $entry->units;
            $this->assertGreaterThanOrEqual(0, $running, 'The ledger replay went negative at entry '.$entry->id);
            $this->assertSame($running, (int) $entry->balance_after, 'balance_after must chain at entry '.$entry->id);
        }
        $net = $opening + (int) WalletLedgerEntry::query()->where('wallet_account_id', $wallet->id)->where('direction', 'credit')->sum('units')
            - (int) WalletLedgerEntry::query()->where('wallet_account_id', $wallet->id)->where('direction', 'debit')->sum('units');
        $this->assertSame($expectedBalance, (int) $wallet->balance_units, 'Final wallet balance.');
        $this->assertSame((int) $wallet->balance_units, $net, 'Ledger credits minus debits must equal the wallet balance.');
        $this->assertSame($running, (int) $wallet->balance_units);
        $this->assertGreaterThanOrEqual(0, (int) $wallet->balance_units);
    }
}
