<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SettleCallAtFundedHorizon;
use App\Models\CallSession;
use App\Models\User;
use App\Services\Calls\CallService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/**
 * Owner rule: a connected call may only end automatically when the boy (the only caller, see CallService: caller must be
 * a boy, callee a girl) has no coin balance left for the next minute, or on genuine connection loss (Agora reports a
 * participant left, or a side sends no heartbeat for 60 s, billed only up to the last proof of life). Admin end, member
 * suspension and hang-up are explicit actions. Nothing else (scheduler, sweeper, queue jobs, token renewal, timeout
 * leave reasons) may end a call whose boy can still pay.
 *
 * The simulation drives the real entry points second by second under a frozen clock: heartbeat and token endpoints,
 * the calls:sweep command, and the queued SettleCallAtFundedHorizon jobs (run when their delay is due, like a worker).
 * Video: 40 coins and 240 paise to the host per minute.
 */
final class CallAutoEndRuleTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private const NCS_SECRET = 'fixture-ncs';

    private int $notice = 0;

    /** @var array<int,true> queued jobs already executed by the simulated worker */
    private array $ranJobs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->bootCallFixtures();
        Queue::fake();
    }

    protected function tearDown(): void
    {
        CallSession::clearBootedModels();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Accept at a sub-second instant (as in production, where answered_at carries microseconds).
     *
     * @return array{0:User,1:User,2:CallSession,3:CarbonImmutable}
     */
    private function ongoing(int $coins, string $type = 'video'): array
    {
        $boy = $this->boy($coins);
        $girl = $this->girl();
        $started = $this->startVideoCall($boy, $girl, 'auto-end-key-0001', $type)['call']['id'];
        $this->travelTo(Carbon::now()->addMicroseconds(250000));
        $this->actingAs($girl)->postJson("/api/v1/calls/{$started}/accept")->assertOk();
        $call = CallSession::query()->findOrFail($started);

        return [$boy, $girl, $call, CarbonImmutable::instance($call->answered_at)];
    }

    private function at(CarbonImmutable $answered, int $seconds): void
    {
        $this->travelTo($answered->addSeconds($seconds));
    }

    private function beat(User $user, CallSession $call): void
    {
        $this->actingAs($user)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
    }

    /** Token expiry (unix seconds) the server hands out right now. */
    private function token(User $user, CallSession $call): int
    {
        $rtc = $this->actingAs($user)->postJson("/api/v1/calls/{$call->id}/token")->assertOk()->json('data.rtc');

        return Carbon::parse($rtc['expires_at'])->timestamp;
    }

    /** Run every queued settle job whose delay is due, once, like a queue worker. */
    private function runDueJobs(): void
    {
        foreach (Queue::pushed(SettleCallAtFundedHorizon::class) as $job) {
            $id = spl_object_id($job);
            if (isset($this->ranJobs[$id])) {
                continue;
            }
            if ($job->delay === null || Carbon::parse($job->delay)->getTimestamp() <= now()->getTimestamp()) {
                $this->ranJobs[$id] = true;
                $job->handle(app(CallService::class));
            }
        }
    }

    /**
     * A healthy call: both apps beat every 15 s and renew their RTC token 30 s before it expires (Agora's
     * token-will-expire), the scheduler sweeps every $sweepEvery seconds and the worker runs due jobs every second.
     * Asserts every second: ongoing, funded_until ahead, both tokens still valid, never prepaid more than one minute.
     *
     * @return array{0:int,1:int} final token expiries (boy, girl)
     */
    private function simulateHealthyCall(User $boy, User $girl, CallSession $call, CarbonImmutable $answered, int $seconds, int $sweepEvery = 60): array
    {
        $expiry = [$boy->id => $this->token($boy, $call), $girl->id => $this->token($girl, $call)];
        $tried = [];

        for ($t = 1; $t <= $seconds; $t++) {
            $this->at($answered, $t);
            $this->runDueJobs();
            if ($t % 15 === 0) {
                $this->beat($boy, $call);
                $this->beat($girl, $call);
            }
            if ($t % $sweepEvery === 0) {
                Artisan::call('calls:sweep');
            }
            foreach ([$boy, $girl] as $user) {
                // Renew 30 s before expiry; a token that the server could not extend (balance for the paid time only) is not asked again.
                if ($expiry[$user->id] - now()->getTimestamp() <= 30 && ($tried[$user->id] ?? null) !== $expiry[$user->id]) {
                    $tried[$user->id] = $expiry[$user->id];
                    $expiry[$user->id] = $this->token($user, $call);
                }
            }

            $row = $call->fresh();
            $this->assertSame(CallSession::STATUS_ONGOING, $row->status, "call ended at +{$t}s with reason {$row->end_reason}");
            $this->assertNull($row->end_reason, "+{$t}s");
            $this->assertTrue($row->funded_until->getTimestamp() > now()->getTimestamp(), "funded_until must be ahead at +{$t}s");
            foreach ($expiry as $uid => $exp) {
                $this->assertGreaterThan(now()->getTimestamp(), $exp, "token of {$uid} expired at +{$t}s");
            }
            $this->assertLessThanOrEqual(intdiv($t + 59, 60) + 1, $row->billed_minutes, "never prepay more than one minute ahead at +{$t}s");
            $this->assertGreaterThanOrEqual(intdiv($t + 59, 60), $row->billed_minutes, "every started minute is billed at +{$t}s");
        }

        return [$expiry[$boy->id], $expiry[$girl->id]];
    }

    private function webhook(CallSession $call, int $uid, int $reason, int $ts): void
    {
        $raw = (string) json_encode([
            'noticeId' => 'auto-end-notice-'.(++$this->notice),
            'productId' => 1,
            'eventType' => 108,
            'notifyMs' => $ts * 1000,
            'sid' => 'sid-1',
            'payload' => ['channelName' => $call->channel_name, 'uid' => $uid, 'platform' => 1, 'clientSeq' => 1, 'ts' => $ts, 'reason' => $reason, 'duration' => 30],
        ]);
        $this->call('POST', '/api/v1/agora/notifications', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AGORA_SIGNATURE_V2' => hash_hmac('sha256', $raw, self::NCS_SECRET),
        ], $raw)->assertOk();
    }

    // ---------------------------------------------------------------- (a) healthy funded call never auto-ends

    public function test_a_funded_call_with_heartbeats_runs_ten_minutes_and_bills_exactly_ten(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing(1000);

        $this->simulateHealthyCall($boy, $girl, $call, $answered, 600);

        $row = $call->fresh();
        $this->assertSame(CallSession::STATUS_ONGOING, $row->status);
        $this->assertSame(11, $row->billed_minutes, 'minute 11 is only prepaid inside the 40 s lookahead');

        $this->at($answered, 600);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();

        $row = $call->fresh();
        $this->assertSame(CallSession::STATUS_ENDED, $row->status);
        $this->assertSame('hangup', $row->end_reason);
        $this->assertSame(10, $row->billed_minutes);
        $this->assertSame(400, $row->coins_charged);
        $this->assertSame(600, $this->coinBalance($boy));
        $this->assertSame(2400, $this->earningsBalance($girl));
    }

    public function test_the_sweeper_running_every_second_never_ends_a_healthy_call_at_any_minute_boundary(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing(1000);

        $this->simulateHealthyCall($boy, $girl, $call, $answered, 250, sweepEvery: 1);

        $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status);
    }

    public function test_tokens_issued_at_every_second_of_a_funded_call_cover_the_next_minute_boundary_or_more(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing(1000);

        // A renewal at 30 s before expiry (Agora's will-expire) must always yield a token that outlives the current minute.
        foreach ([29, 30, 31, 59, 60, 61, 89, 90, 91, 119, 120, 121] as $seconds) {
            $this->at($answered, $seconds);
            $this->beat($boy, $call);
            $this->beat($girl, $call);
            $expiry = $this->token($boy, $call);
            $this->assertGreaterThanOrEqual(30, $expiry - now()->getTimestamp(), "token at +{$seconds}s must live at least 30 s");
            $this->assertSame($call->fresh()->funded_until->getTimestamp(), $expiry);
            $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status);
        }
    }

    // ---------------------------------------------------------------- (b) balance exhaustion is the auto-end

    public function test_the_call_ends_for_balance_exactly_when_the_minute_after_the_last_paid_one_cannot_be_paid(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing(120); // exactly 3 video minutes

        // Healthy for the three paid minutes; a failed prepay of minute 4 must not end anything early.
        $this->simulateHealthyCall($boy, $girl, $call, $answered, 179);
        $row = $call->fresh();
        $this->assertSame(3, $row->billed_minutes);
        $this->assertSame(0, $this->coinBalance($boy));
        $this->assertSame($answered->addSeconds(180)->getTimestamp(), $row->funded_until->getTimestamp());

        // At exactly 180.000 s minute 3 is still running (minute 4 starts only after it).
        $this->at($answered, 180);
        $this->runDueJobs();
        $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status);

        // The worker picks the horizon job up a moment after the paid time is over.
        $this->at($answered, 181);
        $this->runDueJobs();

        $row = $call->fresh();
        $this->assertSame(CallSession::STATUS_ENDED, $row->status);
        $this->assertSame('insufficient_balance', $row->end_reason);
        $this->assertSame(3, $row->billed_minutes);
        $this->assertSame(120, $row->coins_charged);
        $this->assertSame($answered->addSeconds(180)->getTimestamp(), $row->ended_at->getTimestamp());
        $this->assertSame(0, $this->coinBalance($boy));
        $this->assertSame(720, $this->earningsBalance($girl));
    }

    public function test_one_coin_short_for_the_next_minute_still_runs_all_paid_minutes_then_ends_on_balance(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing(119); // 2 minutes + 39 coins

        $this->simulateHealthyCall($boy, $girl, $call, $answered, 119);
        $this->assertSame(2, $call->fresh()->billed_minutes);
        $this->assertSame(39, $this->coinBalance($boy));

        $this->at($answered, 121);
        $this->beat($boy, $call);

        $row = $call->fresh();
        $this->assertSame('insufficient_balance', $row->end_reason);
        $this->assertSame(2, $row->billed_minutes);
        $this->assertSame(39, $this->coinBalance($boy));
        $this->assertSame(480, $this->earningsBalance($girl));
    }

    public function test_a_top_up_during_the_last_paid_minute_keeps_the_call_alive(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing(80); // 2 minutes

        $this->simulateHealthyCall($boy, $girl, $call, $answered, 100);
        $this->assertSame(2, $call->fresh()->billed_minutes);

        $this->fund($boy, 400);
        app(CallService::class)->refreshCallsAfterCoinsAvailable($boy->id);
        $this->assertSame(3, $call->fresh()->billed_minutes);
        $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status);
        $this->assertGreaterThan($answered->addSeconds(120)->getTimestamp(), $this->token($boy, $call));
    }

    // ---------------------------------------------------------------- (c) timeout / reconnect leave reasons never end it

    /** @return array<string,array{0:int}> */
    public static function ignoredLeaveReasons(): array
    {
        return ['timeout 2' => [2], 'timeout 9' => [9], 'timeout 10' => [10], 'unknown 99' => [99], 'internal 4' => [4], 'device switch 5' => [5], 'unknown 999' => [999]];
    }

    #[DataProvider('ignoredLeaveReasons')]
    public function test_agora_timeout_and_reconnect_leave_reasons_never_end_a_funded_call(int $reason): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing(1000);
        $this->at($answered, 30);
        $this->beat($boy, $call);
        $this->beat($girl, $call);
        $before = $call->fresh();

        $this->webhook($call, $boy->id, $reason, $answered->addSeconds(30)->getTimestamp());
        $this->webhook($call, $girl->id, $reason, $answered->addSeconds(30)->getTimestamp());

        $row = $call->fresh();
        $this->assertSame(CallSession::STATUS_ONGOING, $row->status);
        $this->assertNull($row->end_reason);
        $this->assertSame($before->billed_minutes, $row->billed_minutes);
        $this->assertSame($before->coins_charged, $row->coins_charged);

        // And it keeps running through the next minute boundaries afterwards.
        $this->at($answered, 45);
        $this->beat($boy, $call);
        $this->beat($girl, $call);
        $this->at($answered, 75);
        $this->beat($boy, $call);
        $this->beat($girl, $call);
        $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status);
    }

    // ---------------------------------------------------------------- allowed (B): genuine connection loss

    /** @return array<string,array{0:int,1:string}> */
    public static function genuineLeaveReasons(): array
    {
        return ['normal leave 1' => [1, 'hangup'], 'kicked 3' => [3, 'connection_lost'], 'token expired 12' => [12, 'connection_lost']];
    }

    #[DataProvider('genuineLeaveReasons')]
    public function test_a_genuine_agora_leave_ends_the_call_billed_only_to_the_leave(int $reason, string $endReason): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing(1000);
        $this->at($answered, 30);
        $this->beat($boy, $call);
        $this->beat($girl, $call);
        $this->at($answered, 35);

        $this->webhook($call, $girl->id, $reason, $answered->addSeconds(32)->getTimestamp());

        $row = $call->fresh();
        $this->assertSame(CallSession::STATUS_ENDED, $row->status);
        $this->assertSame($endReason, $row->end_reason);
        $this->assertSame(1, $row->billed_minutes);
        $this->assertSame(960, $this->coinBalance($boy));
        $this->assertSame(240, $this->earningsBalance($girl));
    }

    public function test_one_side_silent_for_sixty_seconds_ends_connection_lost_billed_to_the_last_proof_of_life(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing(1000);
        $this->at($answered, 30);
        $this->beat($boy, $call);
        $this->beat($girl, $call); // her last proof of life

        foreach ([45, 60, 75, 90] as $seconds) {
            $this->at($answered, $seconds);
            $this->beat($boy, $call);
            $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status, "+{$seconds}s: she has been silent for at most 60 s");
        }

        $this->at($answered, 105);
        $this->beat($boy, $call);

        $row = $call->fresh();
        $this->assertSame(CallSession::STATUS_ENDED, $row->status);
        $this->assertSame('connection_lost', $row->end_reason);
        $this->assertSame($answered->addSeconds(90)->getTimestamp(), $row->ended_at->getTimestamp(), 'billed to the latest proof of life (the boy at +90 s)');
        $this->assertSame(2, $row->billed_minutes);
        $this->assertSame(920, $this->coinBalance($boy));
        $this->assertSame(480, $this->earningsBalance($girl));
    }

    public function test_the_boy_silent_for_sixty_seconds_also_ends_connection_lost(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing(1000);
        $this->at($answered, 15);
        $this->beat($boy, $call);
        $this->beat($girl, $call);
        $this->at($answered, 30);
        $this->beat($girl, $call);
        $this->at($answered, 77);
        $this->beat($girl, $call);

        $row = $call->fresh();
        $this->assertSame('connection_lost', $row->end_reason);
        $this->assertSame($answered->addSeconds(30)->getTimestamp(), $row->ended_at->getTimestamp());
        $this->assertSame(1, $row->billed_minutes);
        $this->assertSame(960, $this->coinBalance($boy));
    }

    public function test_both_sides_silent_end_via_the_sweeper_billed_to_the_last_proof(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing(1000);
        $this->at($answered, 30);
        $this->beat($boy, $call);
        $this->beat($girl, $call);

        $this->at($answered, 91);
        Artisan::call('calls:sweep');

        $row = $call->fresh();
        $this->assertSame('connection_lost', $row->end_reason);
        $this->assertSame($answered->addSeconds(30)->getTimestamp(), $row->ended_at->getTimestamp());
        $this->assertSame(1, $row->billed_minutes);
        $this->assertSame(960, $this->coinBalance($boy));
        $this->assertSame(240, $this->earningsBalance($girl));
    }

    public function test_the_sweeper_alone_does_not_end_a_call_where_both_sides_beat_within_sixty_seconds(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing(1000);
        $this->at($answered, 45);
        $this->beat($boy, $call);
        $this->beat($girl, $call);

        $this->at($answered, 100); // last proof 55 s ago
        Artisan::call('calls:sweep');

        $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status);
    }

    // ---------------------------------------------------------------- allowed (C): explicit actions

    public function test_hangup_admin_end_and_member_suspension_are_the_explicit_ways_to_end_a_funded_call(): void
    {
        foreach (['hangup', 'admin_ended', 'ineligible'] as $expected) {
            [$boy, $girl, $call, $answered] = $this->ongoing(1000);
            $this->at($answered, 20);
            $this->beat($boy, $call);
            $this->beat($girl, $call);

            match ($expected) {
                'hangup' => $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/end")->assertOk(),
                'admin_ended' => app(CallService::class)->endByAdmin($call->fresh()),
                'ineligible' => app(CallService::class)->endActiveCallsFor($girl, 'ineligible'),
            };

            $row = $call->fresh();
            $this->assertSame(CallSession::STATUS_ENDED, $row->status, $expected);
            $this->assertSame($expected, $row->end_reason);
            $this->assertSame(1, $row->billed_minutes, $expected);
            $this->assertSame(960, $this->coinBalance($boy), $expected);
            $this->assertSame(240, $this->earningsBalance($girl), $expected);

            // Free the pair for the next loop iteration.
            $this->travelTo(now()->addMinutes(5));
        }
    }

    public function test_the_reverse_direction_girl_calling_boy_is_not_a_call_the_product_allows(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();

        $this->actingAs($girl)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $boy->id, 'idempotency_key' => 'girl-to-boy-0001'])
            ->assertForbidden();
        $this->assertSame(0, CallSession::query()->count());
    }
}
