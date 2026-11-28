<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Jobs\SettleCallAtFundedHorizon;
use App\Models\CallSession;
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
        $boy = $this->boy(200);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertOk()
            ->assertJsonPath('data.call.billing.low_balance', false);
        Queue::assertPushed(SettleCallAtFundedHorizon::class, 1);

        // Coins spent elsewhere during the minute: the queued settle still ends the call at the horizon.
        $this->fund($boy, 10);
        $this->travel(60)->seconds();
        (new SettleCallAtFundedHorizon($call->id))->handle(app(CallService::class));
        $this->assertSame('insufficient_balance', $call->fresh()->end_reason);
        $this->assertSame(1, $call->fresh()->billed_minutes);
    }

    public function test_the_queued_settle_ends_the_call_exactly_at_the_paid_horizon_without_any_client_and_tells_both(): void
    {
        Queue::fake();
        $boy = $this->boy(50);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $horizon = $call->fresh()->funded_until;

        Event::fake([MemberPageUpdated::class]);
        $this->travel(60)->seconds();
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
        Queue::assertPushed(SettleCallAtFundedHorizon::class, 2);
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
        $boy = $this->boy(50);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        $this->travelTo(now()->addMilliseconds(59_400));
        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertOk()
            ->assertJsonPath('data.call.status', 'ongoing')
            ->assertJsonPath('data.call.billing.seconds_remaining', 1);

        $this->travelTo(now()->addMilliseconds(600));
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()
            ->assertJsonPath('data.call.status', 'ended')
            ->assertJsonPath('data.call.end_reason', 'insufficient_balance');
    }

    public function test_the_sweeper_tells_both_participants_when_it_ends_a_call(): void
    {
        Queue::fake();
        $boy = $this->boy(50);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        Event::fake([MemberPageUpdated::class]);
        $this->travel(60)->seconds();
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
