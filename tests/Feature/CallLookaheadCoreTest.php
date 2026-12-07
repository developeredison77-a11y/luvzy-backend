<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** Core proof of one-minute-ahead funding (40 s lookahead): video = 40 coins / 240 paise per minute. */
final class CallLookaheadCoreTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->bootCallFixtures();
        config(['agora.heartbeat_stale' => 100000]);
    }

    public function test_a_token_renewal_thirty_seconds_before_expiry_extends_the_token_to_the_next_minute(): void
    {
        $boy = $this->boy(1000);
        $call = $this->answeredCall($boy, $this->girl());
        $answered = $call->answered_at->copy();

        $this->travelTo($answered->copy()->addSeconds(30));
        $rtc = $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/token")->assertOk()->json('data.rtc');

        $this->assertSame($answered->copy()->addSeconds(120)->timestamp, Carbon::parse($rtc['expires_at'])->timestamp);
        $row = $call->fresh();
        $this->assertSame(2, $row->billed_minutes);
        $this->assertSame($answered->copy()->addSeconds(120)->timestamp, $row->funded_until->timestamp);
        $this->assertSame(920, $this->coinBalance($boy));
    }

    public function test_a_hang_up_inside_a_prepaid_unstarted_minute_refunds_exactly_that_minute(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $answered = $call->answered_at->copy();

        $this->travelTo($answered->copy()->addSeconds(30));
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->assertSame(2, $call->fresh()->billed_minutes);
        $this->assertSame(920, $this->coinBalance($boy));

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk()->assertJsonPath('data.call.status', 'ended');
        // A replayed end never refunds twice.
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();

        $row = $call->fresh();
        $this->assertSame(1, $row->billed_minutes);
        $this->assertSame(40, $row->coins_charged);
        $this->assertSame(240, $row->host_earnings_paise);
        $this->assertSame($answered->copy()->addSeconds(60)->timestamp, $row->funded_until->timestamp);
        $this->assertSame($answered->copy()->addSeconds(30)->timestamp, $row->ended_at->timestamp);
        $this->assertSame(960, $this->coinBalance($boy));
        $this->assertSame(240, $this->earningsBalance($girl));
        $this->assertSame(1, DB::table('call_minute_reversals')->where('call_session_id', $call->id)->where('minute', 2)->count());
        $this->assertSame(1, DB::table('call_minute_reversals')->count());
    }

    public function test_with_too_few_coins_there_is_no_extension_and_the_call_ends_at_the_funded_horizon(): void
    {
        $boy = $this->boy(50); // 10 left after minute one: cannot fund minute two
        $call = $this->answeredCall($boy, $this->girl());
        $answered = $call->answered_at->copy();

        $this->travelTo($answered->copy()->addSeconds(30));
        $rtc = $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/token")->assertOk()->json('data.rtc');
        $this->assertSame($answered->copy()->addSeconds(60)->timestamp, Carbon::parse($rtc['expires_at'])->timestamp);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()->assertJsonPath('data.call.status', 'ongoing');
        $this->assertSame(1, $call->fresh()->billed_minutes);
        $this->assertSame(10, $this->coinBalance($boy));

        $this->travelTo($answered->copy()->addSeconds(60)->addMillisecond());
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $row = $call->fresh();
        $this->assertSame(CallSession::STATUS_ENDED, $row->status);
        $this->assertSame('insufficient_balance', $row->end_reason);
        $this->assertSame($answered->copy()->addSeconds(60)->timestamp, $row->ended_at->timestamp);
        $this->assertSame(1, $row->billed_minutes);
        $this->assertSame(10, $this->coinBalance($boy));
    }
}
