<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallSession;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Wallet\CallEarningsReceivableService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\FinancialMySqlHarness;
use Tests\TestCase;

/** Run only against an explicitly provisioned, migrated, synthetic local MySQL database. */
final class FinancialMySqlCallConcurrencyTest extends TestCase
{
    use FinancialMySqlHarness;

    public function test_duplicate_minute_settlement_from_two_processes_charges_once(): void
    {
        $plan = $this->plan(videoRate: 40, commission: '30.00');
        $boy = $this->boy(500);
        $girl = $this->girl($plan->id);
        $call = $this->ongoingCall($boy, $girl, answeredAgoSec: 70, chargedMinutes: 1);
        $jobsBefore = DB::table('jobs')->count();
        $this->assertSame(460, $this->wallet($boy->id, 'coins'));

        $results = $this->race([['call-settle', ['call_id' => $call->id]], ['call-settle', ['call_id' => $call->id]]]);

        $this->assertSame(['ok:ongoing:2', 'ok:ongoing:2'], $results);
        $key = "call:{$call->id}:minute:2";
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', $key)->count());
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', $key.':earning')->count());
        $this->assertSame(420, $this->wallet($boy->id, 'coins'));
        $this->assertSame($this->expectedHostPaise() * 2, $this->wallet($girl->id, 'earnings'));
        $this->assertSame(480, $this->wallet($girl->id, 'earnings'));
        $fresh = $call->fresh();
        $this->assertSame(2, $fresh->billed_minutes);
        $this->assertSame(80, $fresh->coins_charged);
        $this->assertSame(480, $fresh->host_earnings_paise);
        $this->assertSame($fresh->answered_at->addSeconds(120)->format('Y-m-d H:i:s.u'), $fresh->funded_until->format('Y-m-d H:i:s.u'));
        $this->assertSame($jobsBefore, DB::table('jobs')->count(), 'Workers must not enqueue jobs.');
    }

    public function test_duplicate_late_leave_delivery_reverses_once_with_receivable(): void
    {
        [$boy, $girl, $call, $answered] = $this->lateLeaveFixture();
        $left = $this->leftAt($answered, 59);

        $results = $this->race([
            ['call-leave', ['call_id' => $call->id, 'uid' => $girl->id, 'reason' => 1, 'left_at' => $left]],
            ['call-leave', ['call_id' => $call->id, 'uid' => $girl->id, 'reason' => 1, 'left_at' => $left]],
        ]);

        $this->assertSame(['ok', 'ok'], $results);
        $this->assertLateLeaveConverged($call, $boy, $girl, $answered->addSeconds(59), $girl->id);
    }

    public function test_out_of_order_leaves_from_both_participants_converge(): void
    {
        [$boy, $girl, $call, $answered] = $this->lateLeaveFixture();

        $results = $this->race([
            ['call-leave', ['call_id' => $call->id, 'uid' => $girl->id, 'reason' => 1, 'left_at' => $this->leftAt($answered, 59)]],
            ['call-leave', ['call_id' => $call->id, 'uid' => $boy->id, 'reason' => 1, 'left_at' => $this->leftAt($answered, 100)]],
        ]);

        $this->assertSame(['ok', 'ok'], $results);
        // Whichever order the locks were taken, the earlier leave (girl, +59s) wins the final end state.
        $this->assertLateLeaveConverged($call, $boy, $girl, $answered->addSeconds(59), $girl->id);
    }

    /** @return array{0: User, 1: User, 2: CallSession, 3: CarbonImmutable} */
    private function lateLeaveFixture(): array
    {
        $plan = $this->plan(videoRate: 40, commission: '30.00');
        $boy = $this->boy(500);
        $girl = $this->girl($plan->id);
        $call = $this->endedCall($boy, $girl, answeredAgoSec: 150, chargedMinutes: 3);
        $this->assertSame(380, $this->wallet($boy->id, 'coins'));
        $this->assertSame(720, $this->wallet($girl->id, 'earnings'));
        // Synthetic: the host already spent most of the earnings, so only part of the reversal is recoverable.
        WalletAccount::query()->where('user_id', $girl->id)->where('asset_type', 'earnings')->firstOrFail()->forceFill(['balance_units' => 100])->save();

        return [$boy, $girl, $call, CarbonImmutable::instance($call->answered_at)];
    }

    private function leftAt(CarbonImmutable $answered, int $seconds): string
    {
        return $answered->addSeconds($seconds)->format('Y-m-d\TH:i:s.uP');
    }

    private function assertLateLeaveConverged(CallSession $call, User $boy, User $girl, CarbonImmutable $endedAt, int $endedBy): void
    {
        $fresh = $call->fresh();
        $this->assertSame(1, $fresh->billed_minutes);
        $this->assertSame(40, $fresh->coins_charged);
        $this->assertSame(240, $fresh->host_earnings_paise);
        $this->assertSame(460, $this->wallet($boy->id, 'coins'));
        $this->assertSame(0, $this->wallet($girl->id, 'earnings'));
        $this->assertSame('ended', $fresh->status);
        $this->assertSame('hangup', $fresh->end_reason);
        $this->assertSame($endedBy, (int) $fresh->ended_by_user_id);
        $this->assertSame($endedAt->format('Y-m-d H:i:s.u'), $fresh->ended_at->format('Y-m-d H:i:s.u'));

        $rows = DB::table('call_minute_reversals')->where('call_session_id', $call->id)->orderBy('minute')->get();
        $ints = fn (string $column): array => $rows->pluck($column)->map(fn ($v): int => (int) $v)->all();
        $this->assertSame([2, 3], $ints('minute'));
        $this->assertSame([40, 40], $ints('coins'));
        $this->assertSame([240, 240], $ints('host_paise'));
        $this->assertSame([240, 140], $ints('receivable_paise'));
        $this->assertSame([0, 0], $ints('recovered_paise'));
        $this->assertSame(380, app(CallEarningsReceivableService::class)->outstanding($girl->id));

        $ledger = fn (string $type) => WalletLedgerEntry::query()->where('reference_type', $type)->where('reference_id', (string) $call->id);
        $this->assertSame(2, $ledger('call_minute_reversal')->count());
        $this->assertSame([40, 40], $ledger('call_minute_reversal')->orderBy('id')->pluck('units')->map(fn ($u): int => (int) $u)->all());
        $this->assertSame(1, $ledger('call_earning_recovery')->count());
        $this->assertSame(100, (int) $ledger('call_earning_recovery')->value('units'));
        foreach ([2, 3] as $minute) {
            $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:{$minute}:reversal")->count());
        }
    }

    private function wallet(int $userId, string $type): int
    {
        return (int) WalletAccount::query()->where('user_id', $userId)->where('asset_type', $type)->value('balance_units');
    }
}
