<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SettleCallAtFundedHorizon;
use App\Models\CallSession;
use App\Models\WalletLedgerEntry;
use App\Services\Calls\CallService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** Edge cases around the paid horizon: audio rate, exact boundary, top-up at the horizon, idempotency, ringing calls. */
final class CallBalanceExhaustionEdgeTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->bootCallFixtures();
    }

    private function settle(int $id): void
    {
        (new SettleCallAtFundedHorizon($id))->handle(app(CallService::class));
    }

    public function test_audio_rate_warns_and_ends_at_the_horizon_with_the_audio_host_share(): void
    {
        Queue::fake();
        config(['agora.heartbeat_stale' => 100000]); // no heartbeats are simulated past 60s
        $boy = $this->boy(30); // audio 20 coins/min: 10 left after minute one, less than a minute.
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl, 'audio');
        $horizon = $call->fresh()->funded_until;

        $this->assertSame(10, $this->coinBalance($boy));
        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertOk()
            ->assertJsonPath('data.call.billing.low_balance', true)
            ->assertJsonPath('data.call.billing.seconds_remaining', 60);
        Queue::assertPushed(SettleCallAtFundedHorizon::class, fn (SettleCallAtFundedHorizon $job): bool => $job->delay !== null && ! $job->delay->lt($horizon) && $job->delay->lte($horizon->copy()->addSecond()));

        $this->travel(61)->seconds();
        $this->settle($call->id);

        $row = $call->fresh();
        $this->assertSame('insufficient_balance', $row->end_reason);
        $this->assertSame($horizon->format('Y-m-d H:i:s.u'), $row->ended_at->format('Y-m-d H:i:s.u'));
        $this->assertSame(20, $row->coins_charged);
        $this->assertSame(10, $this->coinBalance($boy));
        $this->assertSame(120, $this->earningsBalance($girl));
    }

    public function test_balance_of_exactly_one_more_minute_is_not_low(): void
    {
        Queue::fake();
        $girl = $this->girl();
        $rich = $this->boy(80); // 40 left after minute one = exactly one more video minute.
        $call = $this->answeredCall($rich, $girl);
        $this->actingAs($rich)->getJson("/api/v1/calls/{$call->id}")->assertOk()
            ->assertJsonPath('data.call.billing.low_balance', false);
        // Every paid minute queues two settles: one lookahead before its horizon (prepay) and one at the horizon.
        Queue::assertPushed(SettleCallAtFundedHorizon::class, 2);
    }

    public function test_one_coin_short_of_a_second_minute_is_low(): void
    {
        Queue::fake();
        $girl = $this->girl();
        $boy = $this->boy(79); // 39 left.
        $call = $this->answeredCall($boy, $girl);
        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertOk()
            ->assertJsonPath('data.call.billing.low_balance', true);
        Queue::assertPushed(SettleCallAtFundedHorizon::class, 2);
    }

    public function test_settle_at_the_horizon_instant_does_nothing_and_one_millisecond_after_it_ends(): void
    {
        Queue::fake();
        config(['agora.heartbeat_stale' => 100000]); // no heartbeats are simulated past 60s
        $boy = $this->boy(50);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $answered = $call->fresh()->answered_at;

        // Exactly 60.000000s is still minute 1, and the failed prepay of minute 2 does not end the call.
        $this->travelTo($answered->copy()->addSeconds(60));
        $this->settle($call->id);
        $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status);
        $this->assertSame(1, $call->fresh()->billed_minutes);
        $this->assertSame(10, $this->coinBalance($boy));

        $this->travelTo($answered->copy()->addSeconds(60)->addMillisecond());
        $this->settle($call->id);
        $row = $call->fresh();
        $this->assertSame(CallSession::STATUS_ENDED, $row->status);
        $this->assertSame('insufficient_balance', $row->end_reason);
        $this->assertSame(10, $this->coinBalance($boy));
    }

    public function test_a_top_up_landing_exactly_at_the_horizon_keeps_the_call_going(): void
    {
        Queue::fake();
        $boy = $this->boy(50);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $answered = $call->fresh()->answered_at;

        $this->travelTo($answered->copy()->addSeconds(60));
        $this->fund($boy, 10 + 40); // Exactly one more minute, arriving at the horizon instant.
        $this->settle($call->id);

        $row = $call->fresh();
        $this->assertSame(CallSession::STATUS_ONGOING, $row->status);
        $this->assertSame(2, $row->billed_minutes);
        $this->assertSame(10, $this->coinBalance($boy));
        $this->assertSame($answered->copy()->addSeconds(120)->getTimestamp(), $row->funded_until->getTimestamp());
        $this->assertSame(480, $this->earningsBalance($girl));
        // Still short for minute three: a new end job is queued for the new horizon.
        Queue::assertPushed(SettleCallAtFundedHorizon::class, fn (SettleCallAtFundedHorizon $job): bool => $job->delay !== null && ! $job->delay->lt($row->funded_until) && $job->delay->lte($row->funded_until->copy()->addSecond()));
    }

    public function test_repeated_job_runs_are_idempotent(): void
    {
        Queue::fake();
        config(['agora.heartbeat_stale' => 100000]); // no heartbeats are simulated: the call must end at the funded horizon, not as stale within the grace
        $boy = $this->boy(50);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        $this->travel(61)->seconds();
        $this->settle($call->id);
        $first = $call->fresh();
        $this->travel(30)->seconds();
        $this->settle($call->id);
        $this->settle($call->id);

        $row = $call->fresh();
        $this->assertSame($first->ended_at->format('Y-m-d H:i:s.u'), $row->ended_at->format('Y-m-d H:i:s.u'));
        $this->assertSame(1, $row->billed_minutes);
        $this->assertSame(10, $this->coinBalance($boy));
        $this->assertSame(240, $this->earningsBalance($girl));
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:1")->count());
        $this->assertSame(0, WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:2")->count());
    }

    public function test_settle_now_on_a_missing_call_is_a_no_op(): void
    {
        app(CallService::class)->settleNow(999_999);
        $this->assertTrue(true);
    }

    public function test_settle_now_does_not_touch_a_ringing_call(): void
    {
        Queue::fake();
        $boy = $this->boy(500);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];

        $this->settle($id);
        $row = CallSession::query()->findOrFail($id);
        $this->assertSame(CallSession::STATUS_RINGING, $row->status);
        $this->assertSame(0, $row->coins_charged);
        $this->assertSame(500, $this->coinBalance($boy));

        // Even past the ring timeout it leaves ring expiry to the poll/sweeper (documented behaviour: ongoing calls only).
        $this->travel(60)->seconds();
        $this->settle($id);
        $this->assertSame(0, CallSession::query()->findOrFail($id)->coins_charged);
        $this->assertSame(500, $this->coinBalance($boy));
    }

    public function test_a_well_funded_caller_exactly_at_the_minute_boundary_is_charged_not_ended(): void
    {
        Queue::fake();
        $boy = $this->boy(200);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        $this->travelTo($call->fresh()->answered_at->copy()->addSeconds(60));
        $this->settle($call->id);
        $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status);
        $this->assertSame(2, $call->fresh()->billed_minutes);
        $this->assertSame(120, $this->coinBalance($boy));
    }
}
