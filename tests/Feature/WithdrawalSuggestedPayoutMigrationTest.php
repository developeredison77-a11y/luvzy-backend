<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The suggested_payout_at migration backfills only that column on existing rows and drops it on down(). */
final class WithdrawalSuggestedPayoutMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_up_backfills_only_the_suggested_payout_column_and_down_drops_it(): void
    {
        config(['earnings.hold_days' => 4]);
        $migration = require base_path('database/migrations/2026_12_21_000002_add_suggested_payout_at_to_withdrawal_requests.php');
        $host = User::factory()->create();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('withdrawal_requests', 'suggested_payout_at'));

        $requested = '2026-12-01 10:00:00';
        $id = DB::table('withdrawal_requests')->insertGetId([
            'request_reference' => (string) Str::uuid(), 'user_id' => $host->id, 'amount_minor' => 50_000, 'status' => 'pending', 'requested_at' => $requested,
            'created_at' => $requested, 'updated_at' => $requested,
        ]);
        $before = (array) DB::table('withdrawal_requests')->where('id', $id)->first();

        $migration->up();
        $migration->up(); // idempotent

        $after = (array) DB::table('withdrawal_requests')->where('id', $id)->first();
        $this->assertSame('2026-12-05 10:00:00', substr((string) $after['suggested_payout_at'], 0, 19));
        unset($after['suggested_payout_at']);
        $this->assertSame($before, $after);

        $migration->down();
        $this->assertFalse(Schema::hasColumn('withdrawal_requests', 'suggested_payout_at'));
        $this->assertSame($before, (array) DB::table('withdrawal_requests')->where('id', $id)->first());
        $migration->up();
    }
}
