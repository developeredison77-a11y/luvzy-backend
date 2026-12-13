<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallSession;
use App\Models\HostCallPlan;
use App\Models\UserNotification;
use App\Models\WalletLedgerEntry;
use App\Services\Calls\AgoraTokenService;
use App\Services\Calls\CallException;
use App\Support\Agora\AccessToken2;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PDOException;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/**
 * Call hardening (review/security fixes C1-C9). Seeded rates (see CallFixtures): one video minute = 40 coins / 240 paise.
 */
final class CallHardeningTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private Carbon $t0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
        $this->seed(NotificationTemplateSeeder::class);
        $this->t0 = now()->copy();
    }

    protected function tearDown(): void
    {
        CallSession::clearBootedModels();
        UserNotification::clearBootedModels();
        parent::tearDown();
    }

    // ================================================================== C1 deadlock retries and after-commit notification

    public function test_c1_a_deadlock_during_heartbeat_is_retried_and_succeeds(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->travelTo($this->t0->copy()->addSeconds(10)); // before the prepay window opens (+20 s), so only the beat is written
        $this->leaveTestTransaction();
        $attempts = $this->failOnceWithDeadlock('updating');

        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()->assertJsonPath('data.call.status', 'ongoing');

        $this->assertSame(2, $attempts(), 'the transaction ran twice: one deadlock victim, one retry');
        $this->assertTrue($call->fresh()->callee_last_seen_at->equalTo($this->t0->copy()->addSeconds(10)));
    }

    public function test_c1_a_deadlock_during_accept_is_retried_and_charges_the_first_minute_exactly_once(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];
        $this->leaveTestTransaction();
        $attempts = $this->failOnceWithDeadlock('updating');

        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/accept")->assertOk()->assertJsonPath('data.call.status', 'ongoing');

        $this->assertSame(2, $attempts());
        $this->assertSame(960, $this->coinBalance($boy));
        $this->assertSame(240, $this->earningsBalance($girl));
        $this->assertSame(2, WalletLedgerEntry::query()->count(), 'one debit and one host credit, the rolled-back first attempt left nothing');
    }

    public function test_c1_a_deadlock_while_creating_a_call_is_retried(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $this->leaveTestTransaction();
        $attempts = $this->failOnceWithDeadlock('creating');

        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'c1-create-000001'])->assertCreated();

        $this->assertSame(2, $attempts());
        $this->assertSame(1, CallSession::query()->count());
    }

    public function test_c1_a_deadlock_in_the_sweeper_is_retried_instead_of_skipping_the_call(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];
        $this->travelTo($this->t0->copy()->addSeconds(60));
        $this->leaveTestTransaction();
        $attempts = $this->failOnceWithDeadlock('updating');

        $this->artisan('calls:sweep')->assertSuccessful();

        $this->assertSame(2, $attempts());
        $this->assertSame('missed', CallSession::query()->findOrFail($id)->status);
        $this->assertSame(1, UserNotification::query()->where('user_id', $girl->id)->where('type', 'call.missed')->count());
    }

    public function test_c1_the_missed_call_notification_is_written_after_the_call_row_transaction_commits(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];
        $this->travelTo($this->t0->copy()->addSeconds(60));
        $baseline = DB::transactionLevel();
        $levels = [];
        UserNotification::creating(function () use (&$levels): void {
            $levels[] = DB::transactionLevel();
        });

        $this->artisan('calls:sweep')->assertSuccessful();

        $this->assertSame([$baseline], $levels, 'written outside the call-row-locked transaction');
        $this->assertSame('missed', CallSession::query()->findOrFail($id)->status);
    }

    // ================================================================== C2 active host plan

    public function test_c2_a_paid_host_with_an_inactive_plan_is_unavailable_for_direct_and_random_calls(): void
    {
        $inactive = HostCallPlan::query()->where('slug', 'premium')->firstOrFail();
        $inactive->forceFill(['is_active' => false])->save();
        $boy = $this->boy(1000);
        $unavailable = $this->girl(true, ['host_call_plan_id' => $inactive->id]);

        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $unavailable->id, 'idempotency_key' => 'c2-direct-000001'])
            ->assertStatus(409)->assertJsonPath('message', 'This host is not available for calls right now.');
        $this->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'idempotency_key' => 'c2-random-000001'])->assertStatus(409);
        $this->assertSame(0, CallSession::query()->count());

        // Random only ever picks the host whose plan is active; a free host is unaffected by plans.
        $active = $this->girl();
        $this->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'idempotency_key' => 'c2-random-000002'])->assertCreated()
            ->assertJsonPath('data.call.peer.id', $active->id);
        $free = $this->girl(false);
        $this->actingAs($this->boy(1000))->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $free->id, 'idempotency_key' => 'c2-free-0000001'])->assertCreated()
            ->assertJsonPath('data.call.is_billable', false);
    }

    // ================================================================== C3 billing precision

    public function test_c3_a_call_answered_at_a_fractional_second_prepays_the_next_minute_only_after_the_window_opens(): void
    {
        config(['agora.heartbeat_stale' => 100000]);
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $this->travelTo($this->t0->copy()->addMicroseconds(850_000));
        $call = $this->answeredCall($boy, $girl);
        $this->assertSame(850_000, $call->answered_at->micro, 'answered_at keeps its microseconds');
        $this->assertSame(850_000, $call->funded_until->micro);

        // 19.15 s after answering: the 40 s window (60 s - 40 s = 20 s) has not opened.
        $this->travelTo($this->t0->copy()->addSeconds(20));
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->assertSame(1, $call->fresh()->billed_minutes);
        $this->assertSame(960, $this->coinBalance($boy));

        // Exactly 20.000000 s after answering: elapsed + 40 s is exactly 60 s, which is still minute 1.
        $this->travelTo($this->t0->copy()->addMicroseconds(20_850_000));
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->assertSame(1, $call->fresh()->billed_minutes);

        // One microsecond later minute 2 is prepaid.
        $this->travelTo($this->t0->copy()->addMicroseconds(20_850_001));
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->assertSame(2, $call->fresh()->billed_minutes);
        $this->assertSame(920, $this->coinBalance($boy));
    }

    public function test_c3_one_microsecond_short_of_the_prepay_boundary_is_still_the_same_minute(): void
    {
        config(['agora.heartbeat_stale' => 100000]);
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $this->travelTo($this->t0);
        $call = $this->answeredCall($boy, $girl);

        $this->travelTo($this->t0->copy()->addSeconds(19)->addMicroseconds(999_999));
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->assertSame(1, $call->fresh()->billed_minutes);
    }

    // ================================================================== C4 snapshot only

    public function test_c4_a_call_without_a_coin_value_snapshot_credits_the_host_nothing(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];
        // The live setting (0.2 INR per coin) is configured, but this call has no snapshot: it must not be used.
        CallSession::query()->whereKey($id)->update(['coin_value_micro_inr' => null]);

        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/accept")->assertOk();

        $call = CallSession::query()->findOrFail($id);
        $this->assertSame(1, $call->billed_minutes);
        $this->assertSame(0, $call->host_earnings_paise);
        $this->assertSame(960, $this->coinBalance($boy), 'the member is still charged');
        $this->assertSame(0, $this->earningsBalance($girl));
        $this->assertSame(0, WalletLedgerEntry::query()->where('reference_type', 'call_minute_earning')->count());
    }

    // ================================================================== C5 token lifetime

    public function test_c5_the_token_of_an_ongoing_billable_call_ends_at_the_funded_horizon(): void
    {
        config(['agora.heartbeat_stale' => 100000]);
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl); // funded_until = t0 + 60

        $this->travelTo($this->t0->copy()->addSeconds(10));
        $response = $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/token")->assertOk();
        $this->assertSame(50, $this->tokenExpiry($response->json('data.rtc.token')));
        $this->assertSame($this->t0->copy()->addSeconds(60)->toIso8601String(), $response->json('data.rtc.expires_at'));

        // Past the first minute the token endpoint settles the due minute first, then issues a token for the new horizon.
        $this->travelTo($this->t0->copy()->addSeconds(70));
        $response = $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/token")->assertOk();
        $fresh = $call->fresh();
        $this->assertSame(2, $fresh->billed_minutes);
        $this->assertTrue($fresh->funded_until->equalTo($this->t0->copy()->addSeconds(120)));
        $this->assertSame(50, $this->tokenExpiry($response->json('data.rtc.token')));
    }

    public function test_c5_renewing_a_token_for_a_call_the_caller_can_no_longer_fund_is_refused_after_settling(): void
    {
        config(['agora.heartbeat_stale' => 100000]);
        $boy = $this->boy(40); // exactly one minute
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        $this->travelTo($this->t0->copy()->addSeconds(75));
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/token")->assertStatus(409);

        $this->assertSame('ended', $call->fresh()->status);
        $this->assertSame('insufficient_balance', $call->fresh()->end_reason);
    }

    public function test_c5_free_calls_keep_the_configured_ttl_and_the_configured_ttl_caps_billable_ones(): void
    {
        $boy = $this->boy(1000);
        $free = $this->girl(false);
        $freeCall = $this->answeredCall($boy, $free, 'video', 'c5-free-0000001');

        $this->actingAs($boy)->postJson("/api/v1/calls/{$freeCall->id}/token")->assertOk();
        $this->assertSame(3600, $this->tokenExpiry($this->actingAs($boy)->postJson("/api/v1/calls/{$freeCall->id}/token")->json('data.rtc.token')));

        config(['agora.token_ttl' => 90]);
        $paid = $this->girl();
        $ringing = $this->startVideoCall($this->boy(1000), $paid, 'c5-paid-0000001');
        $this->assertNull($ringing['rtc']);
        $call = CallSession::query()->findOrFail($ringing['call']['id']);
        $this->actingAs($paid)->postJson("/api/v1/calls/{$call->id}/accept")->assertOk();
        $this->assertSame(60, $this->tokenExpiry($this->actingAs($call->caller)->postJson("/api/v1/calls/{$call->id}/token")->json('data.rtc.token')));
    }

    public function test_c5_expired_paid_horizon_cannot_issue_a_token(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $call->forceFill(['funded_until' => $this->t0->copy()->subSeconds(100)])->save();

        $this->expectException(CallException::class);
        app(AgoraTokenService::class)->ttlFor($call->fresh());
    }

    // ================================================================== C6 random calls

    public function test_c6_a_caller_already_in_a_call_gets_409_immediately_from_random_and_no_candidate_is_tried(): void
    {
        $boy = $this->boy(1000);
        $busyWith = $this->girl();
        $this->answeredCall($boy, $busyWith);
        $other = $this->girl();

        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'idempotency_key' => 'c6-random-000001'])
            ->assertStatus(409)->assertJsonPath('message', 'You are already in a call.');

        $this->assertSame(1, CallSession::query()->count());
        $this->assertSame(0, CallSession::query()->where('callee_id', $other->id)->count());
    }

    public function test_c6_a_stale_call_of_the_caller_is_expired_first_so_random_can_proceed(): void
    {
        $boy = $this->boy(1000);
        $first = $this->girl();
        $stale = $this->startVideoCall($boy, $first, 'c6-stale-0000001')['call']['id'];
        $this->travelTo($this->t0->copy()->addSeconds(60)); // the ring expired, but nothing swept it yet
        $second = $this->girl();

        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'idempotency_key' => 'c6-random-000002'])->assertCreated();

        $this->assertSame('missed', CallSession::query()->findOrFail($stale)->status);
        $this->assertSame(2, CallSession::query()->count());
        $this->assertNotNull($second);
    }

    // ================================================================== C7 sweeper overlap

    public function test_c7_the_sweeper_is_scheduled_without_overlapping_with_a_five_minute_lock(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($event): bool => str_contains((string) $event->command, 'calls:sweep'));

        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(5, $event->expiresAt);
    }

    // ================================================================== C8 enumeration

    public function test_c8_not_found_ineligible_and_blocked_callees_get_one_identical_answer_while_availability_stays_distinct(): void
    {
        $boy = $this->boy(1000);
        $blocked = $this->girl();
        $this->block($boy, $blocked);
        $targets = [
            'missing id' => 9_999_999,
            'unverified' => $this->girl(true, ['is_verified' => false])->id,
            'suspended' => $this->girl(true, ['status' => 'suspended'])->id,
            'blocked' => $blocked->id,
            'not a host' => $this->boy(0)->id,
        ];
        $minor = $this->girl();
        $minor->profile->forceFill(['date_of_birth' => now()->subYears(17)->toDateString()])->save();
        $targets['underage'] = $minor->id;

        $bodies = [];
        $n = 0;
        foreach ($targets as $label => $calleeId) {
            $response = $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $calleeId, 'idempotency_key' => 'c8-probe-'.str_pad((string) ++$n, 7, '0', STR_PAD_LEFT)]);
            $response->assertNotFound();
            $bodies[$label] = $response->json('message');
        }
        $this->assertSame(['This member is not available for calls.'], array_values(array_unique($bodies)));

        // An eligible host keeps the specific, actionable messages.
        $offline = $this->girl(true, ['presence_status' => 'offline']);
        $this->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $offline->id, 'idempotency_key' => 'c8-offline-00001'])
            ->assertStatus(409)->assertJsonPath('message', 'This host is offline right now.');
        $this->assertSame(0, CallSession::query()->count());
    }

    // ================================================================== C9 suspension mid-call

    public function test_c9_a_suspended_callee_ends_a_ringing_call_as_ineligible_with_no_charge(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];
        $girl->forceFill(['status' => 'suspended'])->save();

        $this->actingAs($girl->fresh())->getJson("/api/v1/calls/{$id}")->assertUnauthorized();

        $call = CallSession::query()->findOrFail($id);
        $this->assertSame('failed', $call->status);
        $this->assertSame('ineligible', $call->end_reason);
        $this->assertSame(1000, $this->coinBalance($boy));
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    public function test_c9_billing_is_settled_before_the_call_is_ended_for_a_suspended_member(): void
    {
        config(['agora.heartbeat_stale' => 100000]);
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->travelTo($this->t0->copy()->addSeconds(70)); // minute 2 has started
        $boy->forceFill(['status' => 'suspended'])->save();

        $this->actingAs($boy->fresh())->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertUnauthorized();

        $row = $call->fresh();
        $this->assertSame('ended', $row->status);
        $this->assertSame('ineligible', $row->end_reason);
        $this->assertSame(2, $row->billed_minutes, 'the started second minute is billed before ending');
        $this->assertSame(920, $this->coinBalance($boy));
    }

    public function test_c9_a_failure_while_ending_the_calls_never_changes_the_401_answer(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $boy->forceFill(['status' => 'suspended'])->save();
        CallSession::updating(function (): void {
            throw new \RuntimeException('storage unavailable');
        });

        $this->actingAs($boy->fresh())->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertUnauthorized()->assertJsonPath('message', 'Your account is not active.');

        $this->assertSame('ongoing', $call->fresh()->status);
    }

    // ================================================================== helpers

    /**
     * RefreshDatabase wraps every test in one transaction, which makes the app's own transactions nested, and nested
     * transactions never retry. Commit that wrapper so the app's top-level transaction (and its retry) is exercised.
     * The suite re-migrates the in-memory database afterwards.
     */
    private function leaveTestTransaction(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::commit();
        }
    }

    /**
     * Throw a MySQL-style deadlock the first time the given model event fires.
     *
     * @return callable(): int how many times the event fired
     */
    private function failOnceWithDeadlock(string $event): callable
    {
        $fired = 0;
        CallSession::{$event}(function () use (&$fired): void {
            $fired++;
            if ($fired === 1) {
                throw new QueryException('sqlite', 'update `call_sessions`', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', 40001));
            }
        });

        return function () use (&$fired): int {
            return $fired;
        };
    }

    private function tokenExpiry(string $token): int
    {
        $parsed = new AccessToken2;
        $this->assertTrue($parsed->parse($token));

        return $parsed->expire;
    }
}
