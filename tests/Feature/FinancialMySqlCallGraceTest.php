<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallSession;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Wallet\MemberWalletService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\FinancialMySqlHarness;
use Tests\TestCase;

/**
 * Short paid call refund (10 s grace, 3 per caller per Asia/Kolkata day) under real MySQL concurrency. Run only against an
 * explicitly provisioned, migrated, synthetic local MySQL database. Times are passed to the workers explicitly (they run in
 * separate processes): leaves carry left_at = answered_at + N s, and the fixtures answer calls 15 s or more in the past.
 */
final class FinancialMySqlCallGraceTest extends TestCase
{
    use FinancialMySqlHarness;

    public function test_concurrent_provider_leave_and_admin_end_refund_minute_one_once(): void
    {
        $plan = $this->plan(videoRate: 40, commission: '30.00');
        $boy = $this->boy(500);
        $girl = $this->girl($plan->id);
        $call = $this->ongoingCall($boy, $girl, answeredAgoSec: 15, chargedMinutes: 1);
        $answered = CarbonImmutable::instance($call->answered_at);
        $this->assertSame(460, $this->wallet($boy->id, 'coins'));

        $results = $this->race([
            ['call-leave', ['call_id' => $call->id, 'uid' => $girl->id, 'reason' => 1, 'left_at' => $this->leftAt($answered, 5)]],
            ['call-admin-end', ['call_id' => $call->id]],
        ]);

        $this->assertSame('ok', $results[0]);
        $this->assertContains($results[1], ['ok', 'ok:already-ended']);
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:1:reversal")->count());
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:1:earning:reversal")->count());
        $this->assertSame(1, $this->ledgerCount($call, 'call_grace_refund'));
        $this->assertSame(1, $this->ledgerCount($call, 'call_grace_earning_recovery'));
        $this->assertSame(0, $this->ledgerCount($call, 'call_minute_reversal'));
        $this->assertSame(1, DB::table('call_minute_reversals')->where('call_session_id', $call->id)->count());
        $this->assertSame(1, (int) DB::table('call_minute_reversals')->where('call_session_id', $call->id)->value('minute'));
        $this->assertSame(500, $this->wallet($boy->id, 'coins'));
        $this->assertSame(0, $this->wallet($girl->id, 'earnings'));
        $fresh = $call->fresh();
        $this->assertSame('ended', $fresh->status);
        $this->assertSame(0, $fresh->billed_minutes);
        $this->assertSame(0, $fresh->coins_charged);
        $this->assertSame(0, $fresh->host_earnings_paise);
        $this->assertSame($answered->addSeconds(5)->format('Y-m-d H:i:s.u'), $fresh->ended_at->format('Y-m-d H:i:s.u'));
    }

    public function test_duplicate_and_out_of_order_short_leaves_converge(): void
    {
        $plan = $this->plan(videoRate: 40, commission: '30.00');
        $boy = $this->boy(500);
        $girl = $this->girl($plan->id);
        // Minute 2 is a prepaid look-ahead minute that never started.
        $call = $this->ongoingCall($boy, $girl, answeredAgoSec: 15, chargedMinutes: 2);
        $answered = CarbonImmutable::instance($call->answered_at);
        $this->assertSame(420, $this->wallet($boy->id, 'coins'));

        $results = $this->race([
            ['call-leave', ['call_id' => $call->id, 'uid' => $girl->id, 'reason' => 1, 'left_at' => $this->leftAt($answered, 5)]],
            ['call-leave', ['call_id' => $call->id, 'uid' => $boy->id, 'reason' => 1, 'left_at' => $this->leftAt($answered, 7)]],
        ]);

        $this->assertSame(['ok', 'ok'], $results);
        $this->assertSame(1, $this->ledgerCount($call, 'call_minute_reversal'));
        $this->assertSame(1, $this->ledgerCount($call, 'call_grace_refund'));
        $this->assertSame(1, $this->ledgerCount($call, 'call_grace_earning_recovery'));
        foreach ([1, 2] as $minute) {
            $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:{$minute}:reversal")->count());
            $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:{$minute}:earning:reversal")->count());
        }
        $this->assertSame([1, 2], DB::table('call_minute_reversals')->where('call_session_id', $call->id)->orderBy('minute')->pluck('minute')->map(fn ($m): int => (int) $m)->all());
        $this->assertSame(500, $this->wallet($boy->id, 'coins'), 'Total refund is 2 x rate.');
        $this->assertSame(0, $this->wallet($girl->id, 'earnings'));
        $fresh = $call->fresh();
        $this->assertSame(0, $fresh->billed_minutes);
        $this->assertSame(0, $fresh->coins_charged);
        $this->assertSame(0, $fresh->host_earnings_paise);
        $this->assertSame($answered->addSeconds(5)->format('Y-m-d H:i:s.u'), $fresh->ended_at->format('Y-m-d H:i:s.u'));
    }

    public function test_daily_cap_holds_when_two_calls_of_one_caller_end_together(): void
    {
        $plan = $this->plan(videoRate: 40, commission: '30.00');
        $boy = $this->boy(500);
        $girlA = $this->girl($plan->id);
        $girlB = $this->girl($plan->id);
        $callA = $this->ongoingCall($boy, $girlA, answeredAgoSec: 15, chargedMinutes: 1);
        $callB = $this->ongoingCall($boy, $girlB, answeredAgoSec: 15, chargedMinutes: 1);

        // Two grace refunds already posted today (Asia/Kolkata day), so exactly one slot of the cap of 3 is left.
        $wallets = app(MemberWalletService::class);
        $seed = bin2hex(random_bytes(6));
        foreach ([1, 2] as $n) {
            $wallets->credit($wallets->coinWallet($boy->id), 10, "grace-seed:{$seed}:{$n}", 'call_grace_refund', "seed-{$seed}-{$n}", 'Synthetic earlier grace refund');
        }
        $this->assertSame(2, $this->graceRefundsToday($boy));
        $balanceBefore = $this->wallet($boy->id, 'coins');
        $this->assertSame(420 + 20, $balanceBefore);

        $results = $this->race([
            ['call-leave', ['call_id' => $callA->id, 'uid' => $girlA->id, 'reason' => 1, 'left_at' => $this->leftAt(CarbonImmutable::instance($callA->answered_at), 5)]],
            ['call-leave', ['call_id' => $callB->id, 'uid' => $girlB->id, 'reason' => 1, 'left_at' => $this->leftAt(CarbonImmutable::instance($callB->answered_at), 5)]],
        ]);

        $this->assertSame(['ok', 'ok'], $results, 'No deadlock or lock timeout between the two calls.');
        $this->assertSame(3, $this->graceRefundsToday($boy));
        $this->assertSame(1, $this->ledgerCount($callA, 'call_grace_refund') + $this->ledgerCount($callB, 'call_grace_refund'));
        $this->assertSame($balanceBefore + 40, $this->wallet($boy->id, 'coins'));
        $billed = [$callA->fresh(), $callB->fresh()];
        $refunded = array_values(array_filter($billed, fn (CallSession $c): bool => $c->billed_minutes === 0));
        $kept = array_values(array_filter($billed, fn (CallSession $c): bool => $c->billed_minutes === 1));
        $this->assertCount(1, $refunded);
        $this->assertCount(1, $kept);
        $this->assertSame(0, $refunded[0]->coins_charged);
        $this->assertSame(40, $kept[0]->coins_charged);
        $this->assertSame($this->expectedHostPaise(), $kept[0]->host_earnings_paise);
        $this->assertSame('ended', $kept[0]->status);
        $keptHost = (int) $kept[0]->callee_id;
        $this->assertSame($this->expectedHostPaise(), $this->wallet($keptHost, 'earnings'));
        $this->assertSame(0, $this->ledgerCount($kept[0], 'call_grace_refund'));
    }

    public function test_settle_sweep_and_member_end_race(): void
    {
        $plan = $this->plan(videoRate: 40, commission: '30.00');
        $boy = $this->boy(500);
        $girl = $this->girl($plan->id);
        $call = $this->ongoingCall($boy, $girl, answeredAgoSec: 70, chargedMinutes: 1);
        $answered = CarbonImmutable::instance($call->answered_at);
        // Both sides went silent within 10 s of the answer and the heartbeats are now stale (> 60 s).
        $call->forceFill(['caller_last_seen_at' => $answered->addSeconds(4), 'callee_last_seen_at' => $answered->addSeconds(6)])->save();
        $this->assertSame(460, $this->wallet($boy->id, 'coins'));

        $results = $this->race([
            ['call-settle', ['call_id' => $call->id]],
            ['call-end', ['call_id' => $call->id, 'user_id' => $boy->id]],
        ]);

        $this->assertMatchesRegularExpression('/\Aok:ended:0\z/', $results[0]);
        $this->assertSame('ok', $results[1]);
        $this->assertSame(1, $this->ledgerCount($call, 'call_grace_refund'));
        $this->assertSame(1, $this->ledgerCount($call, 'call_grace_earning_recovery'));
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:1:reversal")->count());
        $this->assertSame(1, DB::table('call_minute_reversals')->where('call_session_id', $call->id)->count());
        $this->assertSame(500, $this->wallet($boy->id, 'coins'));
        $this->assertSame(0, $this->wallet($girl->id, 'earnings'));
        $fresh = $call->fresh();
        $this->assertSame('ended', $fresh->status);
        $this->assertSame(0, $fresh->billed_minutes);
        $this->assertSame(0, $fresh->coins_charged);
        $this->assertSame(0, $fresh->host_earnings_paise);
        $this->assertSame($answered->addSeconds(6)->format('Y-m-d H:i:s.u'), $fresh->ended_at->format('Y-m-d H:i:s.u'));
    }

    private function leftAt(CarbonImmutable $answered, int $seconds): string
    {
        return $answered->addSeconds($seconds)->format('Y-m-d\TH:i:s.uP');
    }

    private function ledgerCount(CallSession $call, string $type): int
    {
        return WalletLedgerEntry::query()->where('reference_type', $type)->where('reference_id', (string) $call->id)->count();
    }

    private function graceRefundsToday(User $boy): int
    {
        $start = CarbonImmutable::now('Asia/Kolkata')->startOfDay();

        return WalletLedgerEntry::query()
            ->where('wallet_account_id', WalletAccount::query()->where('user_id', $boy->id)->where('asset_type', 'coins')->value('id'))
            ->where('reference_type', 'call_grace_refund')
            ->where('created_at', '>=', $start->utc())
            ->where('created_at', '<', $start->addDay()->utc())
            ->count();
    }

    private function wallet(int $userId, string $type): int
    {
        return (int) WalletAccount::query()->where('user_id', $userId)->where('asset_type', $type)->value('balance_units');
    }
}
