<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallSession;
use App\Models\User;
use App\Services\Calls\CallService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\FinancialMySqlHarness;
use Tests\TestCase;

/** Run only against an explicitly provisioned, migrated, synthetic local MySQL database. */
final class FinancialMySqlCallHistoryClearTest extends TestCase
{
    use FinancialMySqlHarness;

    public function test_two_concurrent_first_clears_both_succeed_and_the_watermark_is_the_highest_target(): void
    {
        $plan = $this->plan();
        $boy = $this->boy(2000);
        $girl = $this->girl($plan->id);
        $first = $this->endedCall($boy, $girl)->id;
        $second = $this->endedCall($boy, $girl)->id;
        $third = $this->endedCall($boy, $girl)->id;
        $this->assertSame(0, DB::table('call_history_clears')->where('user_id', $boy->id)->count());
        $moneyBefore = $this->moneyFingerprint($boy->id, $girl->id);

        // Both workers start with no row: they race on the insert-or-ignore and then on the row lock.
        $results = $this->race([
            ['call-history-clear', ['user_id' => $boy->id, 'up_to_id' => $second]],
            ['call-history-clear', ['user_id' => $boy->id, 'up_to_id' => $third]],
        ]);

        $this->assertCount(2, $results);
        $this->assertContains($results[1], ['ok:'.$third], 'The larger request always ends at its own target.');
        $this->assertContains($results[0], ['ok:'.$second, 'ok:'.$third], 'The smaller request returns the stored value: its own target or the higher one.');
        $this->assertSame(1, DB::table('call_history_clears')->where('user_id', $boy->id)->count());
        $this->assertSame($third, (int) DB::table('call_history_clears')->where('user_id', $boy->id)->value('cleared_through_call_id'));
        $this->assertSame([], $this->visibleIds($boy->id, $third), 'Nothing at or below the watermark remains in the history.');
        $this->assertEquals($moneyBefore, $this->moneyFingerprint($boy->id, $girl->id), 'Clearing history never touches money.');
    }

    public function test_concurrent_clears_never_lower_the_watermark(): void
    {
        $plan = $this->plan();
        $boy = $this->boy(2000);
        $girl = $this->girl($plan->id);
        $first = $this->endedCall($boy, $girl)->id;
        $second = $this->endedCall($boy, $girl)->id;
        $third = $this->endedCall($boy, $girl)->id;
        $this->assertSame(['ok:'.$second], $this->race([['call-history-clear', ['user_id' => $boy->id, 'up_to_id' => $second]]]));

        $results = $this->race([
            ['call-history-clear', ['user_id' => $boy->id, 'up_to_id' => $first]],
            ['call-history-clear', ['user_id' => $boy->id, 'up_to_id' => $third]],
        ]);

        $this->assertContains($results[0], ['ok:'.$second, 'ok:'.$third], 'A lower request returns the stored watermark (never its own lower id).');
        $this->assertSame('ok:'.$third, $results[1]);
        $this->assertSame($third, (int) DB::table('call_history_clears')->where('user_id', $boy->id)->value('cleared_through_call_id'));
        $this->assertSame(1, DB::table('call_history_clears')->where('user_id', $boy->id)->count());
    }

    public function test_a_clear_never_passes_a_call_that_is_still_ringing(): void
    {
        $plan = $this->plan();
        $boy = $this->boy(2000);
        $girl = $this->girl($plan->id);
        $ended = $this->endedCall($boy, $girl)->id;
        $live = $this->ringingCall($boy, $girl)->id;
        $this->assertGreaterThan($ended, $live);

        $results = $this->race([
            ['call-history-clear', ['user_id' => $boy->id, 'up_to_id' => $live + 1000]],
            ['call-history-clear', ['user_id' => $boy->id, 'up_to_id' => $live + 1000]],
        ]);

        $this->assertSame(['ok:'.($live - 1), 'ok:'.($live - 1)], $results);
        $this->assertSame(CallSession::STATUS_RINGING, CallSession::query()->findOrFail($live)->status);
        $this->assertContains($live, $this->visibleIds($boy->id, 0));
    }

    private function ringingCall(User $boy, User $girl): CallSession
    {
        $token = bin2hex(random_bytes(8));

        return CallSession::query()->forceCreate([
            'caller_id' => $boy->id, 'callee_id' => $girl->id, 'type' => 'video', 'mode' => 'direct', 'status' => CallSession::STATUS_RINGING,
            'channel_name' => 'fin-'.$token, 'idempotency_key' => 'fin-'.$token, 'rate_coins_per_minute' => 40, 'is_billable' => true,
            'commission_percentage' => '30.00', 'coin_value_micro_inr' => 200000, 'host_call_plan_id' => $girl->hostCallPlan->id,
            'billed_minutes' => 0, 'coins_charged' => 0, 'host_earnings_paise' => 0, 'ring_expires_at' => now()->addMinutes(10),
        ])->fresh();
    }

    /** @return list<int> the member's history ids above the watermark, read through the real service query */
    private function visibleIds(int $userId, int $above): array
    {
        $user = User::query()->findOrFail($userId);

        return collect(app(CallService::class)->history($user, 50)->items())->pluck('id')->map(fn ($id): int => (int) $id)->filter(fn (int $id): bool => $id > $above)->values()->all();
    }

    /** @return array<string, mixed> */
    private function moneyFingerprint(int $boyId, int $girlId): array
    {
        return [
            'ledger' => DB::table('wallet_ledger_entries')->whereIn('wallet_account_id', DB::table('wallet_accounts')->whereIn('user_id', [$boyId, $girlId])->select('id'))->count(),
            'wallets' => DB::table('wallet_accounts')->whereIn('user_id', [$boyId, $girlId])->orderBy('id')->get(['id', 'balance_units'])->all(),
            'calls' => DB::table('call_sessions')->where('caller_id', $boyId)->orderBy('id')->get(['id', 'status', 'coins_charged', 'host_earnings_paise'])->all(),
        ];
    }
}
