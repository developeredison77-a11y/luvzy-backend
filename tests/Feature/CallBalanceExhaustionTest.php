<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Jobs\SettleCallAtFundedHorizon;
use App\Models\CallSession;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\Calls\CallService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/**
 * Coins running out mid-call: the warning data, the server-side end at the exact paid horizon (no client needed),
 * and the precise countdown. Seeded video rate 40 coins/min -> 240 paise host share per minute.
 */
final class CallBalanceExhaustionTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->bootCallFixtures();
    }

    public function test_a_call_that_cannot_fund_its_next_minute_warns_and_queues_its_end_at_the_paid_horizon(): void
    {
        Queue::fake();
        $boy = $this->boy(50);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        $this->assertSame(10, $this->coinBalance($boy));
        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertOk()
            ->assertJsonPath('data.call.billing.low_balance', true)
            ->assertJsonPath('data.call.billing.seconds_remaining', 60);

        Queue::assertPushed(SettleCallAtFundedHorizon::class, function (SettleCallAtFundedHorizon $job) use ($call): bool {
            $horizon = $call->fresh()->funded_until;

            // Never before the paid horizon, and at most one second after it (queue delays are whole seconds).
            return $job->callId === $call->id && $job->delay !== null
                && ! $job->delay->lt($horizon) && $job->delay->lte($horizon->copy()->addSecond());
        });
    }

    public function test_a_well_funded_minute_also_queues_a_settle_that_charges_the_next_minute(): void
    {
        Queue::fake();
        config(['agora.heartbeat_stale' => 100000]); // no heartbeats are simulated past 60s
        $boy = $this->boy(200);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertOk()
            ->assertJsonPath('data.call.billing.low_balance', false);
        // One job at the horizon and one a lookahead (40s) earlier that prepays the next minute.
        Queue::assertPushed(SettleCallAtFundedHorizon::class, 2);

        // Coins spent elsewhere during the minute: the queued settle still ends the call at the horizon.
        $this->fund($boy, 10);
        $this->travel(61)->seconds();
        (new SettleCallAtFundedHorizon($call->id))->handle(app(CallService::class));
        $this->assertSame('insufficient_balance', $call->fresh()->end_reason);
        $this->assertSame(1, $call->fresh()->billed_minutes);
    }

    public function test_the_queued_settle_ends_the_call_exactly_at_the_paid_horizon_without_any_client_and_tells_both(): void
    {
        Queue::fake();
        config(['agora.heartbeat_stale' => 100000]); // no heartbeats are simulated past 60s
        $boy = $this->boy(50);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $horizon = $call->fresh()->funded_until;

        Event::fake([MemberPageUpdated::class]);
        $this->travel(61)->seconds(); // minute 2 has started only after 60.000000s
        (new SettleCallAtFundedHorizon($call->id))->handle(app(CallService::class));

        $row = $call->fresh();
        $this->assertSame(CallSession::STATUS_ENDED, $row->status);
        $this->assertSame('insufficient_balance', $row->end_reason);
        $this->assertSame($horizon->format('Y-m-d H:i:s.u'), $row->ended_at->format('Y-m-d H:i:s.u'));
        $this->assertSame(1, $row->billed_minutes);
        $this->assertSame(40, $row->coins_charged);
        $this->assertSame(10, $this->coinBalance($boy), 'The unpaid minute is never charged.');
        $this->assertSame(240, $this->earningsBalance($girl));
        $this->assertSame(0, WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:2")->count());
        foreach ([$boy->id, $girl->id] as $userId) {
            Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $userId && in_array('calls', $event->resources, true));
        }

        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertOk()
            ->assertJsonPath('data.call.status', 'ended')
            ->assertJsonPath('data.call.end_reason', 'insufficient_balance')
            ->assertJsonPath('data.call.duration_seconds', 60);
    }

    public function test_the_queued_settle_charges_the_next_minute_when_the_caller_added_coins(): void
    {
        Queue::fake();
        $boy = $this->boy(50);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->fund($boy, 10 + 60); // Topped up during the call: enough for one more minute, then low again.

        $this->travel(60)->seconds();
        (new SettleCallAtFundedHorizon($call->id))->handle(app(CallService::class));

        $row = $call->fresh();
        $this->assertSame(CallSession::STATUS_ONGOING, $row->status);
        $this->assertSame(2, $row->billed_minutes);
        $this->assertSame(30, $this->coinBalance($boy));
        Queue::assertPushed(SettleCallAtFundedHorizon::class, 4); // two per charged minute
    }

    public function test_the_queued_settle_does_nothing_early_or_after_the_call_ended(): void
    {
        Queue::fake();
        $boy = $this->boy(50);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        $this->travel(59)->seconds();
        (new SettleCallAtFundedHorizon($call->id))->handle(app(CallService::class));
        $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status);

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end", ['reason' => 'hangup'])->assertOk();
        $ended = $call->fresh();
        $this->travel(5)->seconds();
        (new SettleCallAtFundedHorizon($call->id))->handle(app(CallService::class));
        $this->assertSame('hangup', $call->fresh()->end_reason);
        $this->assertEquals($ended->ended_at, $call->fresh()->ended_at);
        $this->assertSame(10, $this->coinBalance($boy));
    }

    public function test_seconds_remaining_rounds_up_so_a_countdown_never_reaches_zero_before_the_horizon(): void
    {
        Queue::fake();
        config(['agora.heartbeat_stale' => 100000]); // no heartbeats are simulated past 60s
        $boy = $this->boy(50);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        $this->travelTo(now()->addMilliseconds(59_400));
        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertOk()
            ->assertJsonPath('data.call.status', 'ongoing')
            ->assertJsonPath('data.call.billing.seconds_remaining', 1);

        $this->travelTo(now()->addMilliseconds(601));
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()
            ->assertJsonPath('data.call.status', 'ended')
            ->assertJsonPath('data.call.end_reason', 'insufficient_balance');
    }

    /** @return array<string,mixed> */
    private function billingFor(User $viewer, CallSession $call): array
    {
        return $this->actingAs($viewer)->getJson("/api/v1/calls/{$call->id}")->assertOk()->json('data.call.billing');
    }

    public function test_talk_time_adds_the_whole_minutes_the_balance_can_still_fund(): void
    {
        Queue::fake();

        // Rate 40: after minute 1 the balances left are 10, 160 and 90 -> 0, 4 and 2 further minutes.
        foreach ([[50, 60, 0], [200, 300, 4], [130, 180, 2]] as $i => [$coins, $talk, $extra]) {
            $boy = $this->boy($coins);
            $girl = $this->girl();
            $call = $this->answeredCall($boy, $girl, 'video', 'call-key-1000'.$i);
            $billing = $this->billingFor($boy, $call);

            $this->assertSame($talk, $billing['talk_seconds_remaining'], "balance {$coins}");
            $this->assertSame(60, $billing['seconds_remaining']);
            $this->assertSame(
                $call->fresh()->funded_until->copy()->addSeconds($extra * 60)->toIso8601String(),
                $billing['disconnect_at'],
            );
        }
    }

    public function test_paused_coin_spending_means_no_extra_talk_time_even_with_a_high_balance(): void
    {
        Queue::fake();
        $boy = $this->boy(200);
        $call = $this->answeredCall($boy, $this->girl());
        $boy->forceFill(['coin_spending_paused_at' => now(), 'coin_spending_pause_reason' => 'Chargeback'])->save();

        $billing = $this->billingFor($boy, $call);
        $this->assertSame($call->fresh()->funded_until->toIso8601String(), $billing['disconnect_at']);
        $this->assertSame(60, $billing['talk_seconds_remaining']);
        $this->assertSame($billing['seconds_remaining'], $billing['talk_seconds_remaining']);
    }

    public function test_talk_time_is_hidden_from_the_callee_and_null_when_not_ongoing_or_not_billable(): void
    {
        Queue::fake();
        $boy = $this->boy(200);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        $this->actingAs($girl)->getJson("/api/v1/calls/{$call->id}")->assertOk()->assertJsonPath('data.call.billing', null);

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end", ['reason' => 'hangup'])->assertOk();
        $ended = $this->billingFor($boy, $call);
        $this->assertNull($ended['disconnect_at']);
        $this->assertNull($ended['talk_seconds_remaining']);

        $free = $this->answeredCall($this->boy(200), $this->girl(false), 'video', 'call-key-000009');
        $this->assertFalse((bool) $free->is_billable);
        $this->actingAs($free->caller)->getJson("/api/v1/calls/{$free->id}")->assertOk()->assertJsonPath('data.call.billing', null);
    }

    public function test_talk_time_is_null_while_ringing(): void
    {
        $boy = $this->boy(200);
        $id = $this->startVideoCall($boy, $this->girl(), 'call-key-000008')['call']['id'];

        $billing = $this->actingAs($boy)->getJson("/api/v1/calls/{$id}")->assertOk()->json('data.call.billing');
        $this->assertNull($billing['disconnect_at']);
        $this->assertNull($billing['talk_seconds_remaining']);
    }

    public function test_talk_time_rounds_up_within_the_paid_minute_and_a_top_up_raises_it(): void
    {
        Queue::fake();
        $boy = $this->boy(50);
        $call = $this->answeredCall($boy, $this->girl());

        $this->travelTo(now()->addMilliseconds(59_400));
        $this->assertSame(1, $this->billingFor($boy, $call)['talk_seconds_remaining']);

        $this->fund($boy, $this->coinBalance($boy) + 80); // two more funded minutes
        $billing = $this->billingFor($boy, $call);
        // The funded read prepays minute 2 (inside the lookahead window): 61s paid, one more minute still affordable.
        $this->assertSame(121, $billing['talk_seconds_remaining']);
        $this->assertSame(61, $billing['seconds_remaining']);
    }

    public function test_the_sweeper_tells_both_participants_when_it_ends_a_call(): void
    {
        Queue::fake();
        config(['agora.heartbeat_stale' => 100000]); // no heartbeats are simulated past 60s
        $boy = $this->boy(50);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        Event::fake([MemberPageUpdated::class]);
        $this->travel(61)->seconds();
        $totals = app(CallService::class)->sweep();

        $this->assertSame(1, $totals['ended']);
        $this->assertSame('insufficient_balance', $call->fresh()->end_reason);
        foreach ([$boy->id, $girl->id] as $userId) {
            Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $userId && in_array('calls', $event->resources, true));
        }
    }

    public function test_a_caller_who_cannot_pay_one_minute_cannot_start_or_connect(): void
    {
        $boy = $this->boy(39);
        $girl = $this->girl();
        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000001'])
            ->assertStatus(422);
        $this->assertSame(0, CallSession::query()->count());

        // Enough to start ringing, but the coins are gone by the time she accepts.
        $this->fund($boy, 40);
        $id = $this->startVideoCall($boy, $girl, 'call-key-000002')['call']['id'];
        $this->fund($boy, 10);
        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/accept")->assertStatus(422);
        $row = CallSession::query()->findOrFail($id);
        $this->assertSame(CallSession::STATUS_FAILED, $row->status);
        $this->assertSame('insufficient_balance', $row->end_reason);
        $this->assertSame(0, $row->coins_charged);
        $this->assertSame(10, $this->coinBalance($boy));
    }
}
