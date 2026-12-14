<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Gift;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Run only against an explicitly provisioned, migrated, synthetic local MySQL database (same guard as
 * FinancialMySqlConcurrencyTest). Proves the gift row lock pair: a send holds a shared lock on the gift for its whole
 * transaction, so an admin price edit (FOR UPDATE) waits for it, and two sends can hold it together.
 */
final class FinancialMySqlGiftConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $database = getenv('FINANCIAL_MYSQL_DATABASE');
        if (getenv('FINANCIAL_MYSQL_ENABLED') !== '1' || ! is_string($database) || ! preg_match('/\Aluvzy_financial_test_[a-f0-9]{12}\z/', $database) || getenv('FINANCIAL_MYSQL_USER') === false) {
            $this->markTestSkipped('Explicit isolated MySQL test database and credentials are required.');
        }
        $connection = ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306, 'database' => $database,
            'username' => getenv('FINANCIAL_MYSQL_USER'), 'password' => getenv('FINANCIAL_MYSQL_PASSWORD') ?: '',
            'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => ''];
        config(['database.connections.mysql' => $connection, 'database.connections.mysql_b' => $connection, 'database.default' => 'mysql']);
        DB::purge('mysql');
        DB::purge('mysql_b');
    }

    public function test_an_admin_edit_waits_for_a_running_send_and_two_sends_share_the_gift(): void
    {
        $gift = Gift::query()->create(['code' => 'lock-'.bin2hex(random_bytes(4)), 'name' => 'Lock test', 'coin_price' => 5, 'is_active' => true, 'display_order' => 0]);
        $writer = DB::connection('mysql_b');
        $writer->statement('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            DB::beginTransaction();
            Gift::query()->sharedLock()->findOrFail($gift->id);

            // A second send (shared lock) is not blocked.
            $writer->beginTransaction();
            $writer->table('gifts')->where('id', $gift->id)->sharedLock()->first();
            $writer->rollBack();

            // The admin edit (FOR UPDATE) waits and times out while the send's transaction is open.
            $writer->beginTransaction();
            try {
                $writer->table('gifts')->where('id', $gift->id)->lockForUpdate()->first();
                $this->fail('The admin write should have waited for the send.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('Lock wait timeout', $exception->getMessage());
            } finally {
                $writer->rollBack();
            }

            DB::commit();
            // Once the send committed, the edit goes through.
            $writer->beginTransaction();
            $this->assertNotNull($writer->table('gifts')->where('id', $gift->id)->lockForUpdate()->first());
            $writer->rollBack();
        } finally {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            Gift::query()->whereKey($gift->id)->delete();
        }
    }
}
