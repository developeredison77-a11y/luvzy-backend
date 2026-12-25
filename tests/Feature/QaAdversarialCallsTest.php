<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallSession;
use App\Models\User;
use App\Models\UserInteraction;
use App\Models\UserNotification;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/**
 * Independent QA: adversarial call lifecycle and billing checks through HTTP only.
 *
 * Seeded rates (see CallFixtures): one video minute = 40 coins, host share 240 paise; one audio minute = 20 coins / 120 paise.
 * Tests that assert exact minute arithmetic raise the stale threshold so staleness cannot mask the billing maths;
 * staleness and suspension behaviour have their own tests.
 */
final class QaAdversarialCallsTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private Carbon $t0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
        $this->t0 = now()->copy();
    }

    // ================================================================== eligibility and pairing

    public function test_nobody_can_call_themselves_and_only_boy_to_girl_pairs_are_allowed(): void
    {
        $boy = $this->boy(1000);
        $otherBoy = $this->boy(1000, ['presence_status' => 'online', 'audio_call_enabled' => true, 'video_call_enabled' => true]);
        $girl = $this->girl();
        $otherGirl = $this->girl();

        // C8 (behaviour change): a boy's call to a non-host (himself, another boy) now gets the generic 404 instead of a
        // distinct 403, so the callee id cannot be used to probe roles. The explicit girl -> anyone rule stays 403.
        $attempts = [
            'boy calls himself' => [$boy, $boy->id, 404],
            'girl calls herself' => [$girl, $girl->id, 403],
            'boy to boy' => [$boy, $otherBoy->id, 404],
            'girl to boy' => [$girl, $boy->id, 403],
            'girl to girl' => [$girl, $otherGirl->id, 403],
        ];
        $n = 0;
        foreach ($attempts as $label => [$caller, $calleeId, $status]) {
            $this->actingAs($caller->fresh())->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $calleeId, 'idempotency_key' => 'qa-pair-'.str_pad((string) ++$n, 8, '0', STR_PAD_LEFT)])
                ->assertStatus($status, $label);
        }

        $this->assertSame(0, CallSession::query()->count());
        $this->assertSame(0, WalletLedgerEntry::query()->count());
        $this->assertSame(1000, $this->coinBalance($boy));
    }

    public function test_a_block_in_either_direction_prevents_a_call_and_leaves_no_trace(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();

        // C8 (behaviour change): a blocked pair gets the generic 404 for direct calls (was a distinct 403).
        $this->block($boy, $girl);
        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'qa-block-000001'])->assertNotFound();
        $this->postJson('/api/v1/calls', ['type' => 'video', 'profile_key' => $this->profileKey($girl), 'idempotency_key' => 'qa-block-000002'])->assertNotFound();
        $this->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'idempotency_key' => 'qa-block-000003'])->assertStatus(409);

        UserInteraction::query()->delete();
        $this->block($girl, $boy);
        $this->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'qa-block-000004'])->assertNotFound();
        $this->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'idempotency_key' => 'qa-block-000005'])->assertStatus(409);

        $this->assertSame(0, CallSession::query()->count());
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    public function test_a_block_placed_while_ringing_stops_the_accept_and_charges_nothing(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->startVideoCall($boy, $girl)['call'];

        $this->block($girl, $boy);
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call['id']}/accept")->assertForbidden();

        $row = CallSession::query()->findOrFail($call['id']);
        $this->assertSame('failed', $row->status);
        $this->assertSame('blocked', $row->end_reason);
        $this->assertSame(1000, $this->coinBalance($boy));
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    public function test_offline_disabled_unplanned_or_unverified_callee_is_refused_without_a_call_row(): void
    {
        $boy = $this->boy(1000);
        $cases = [
            'offline' => [$this->girl(true, ['presence_status' => 'offline']), 'video', 409],
            'busy presence' => [$this->girl(true, ['presence_status' => 'busy']), 'video', 409],
            'video disabled' => [$this->girl(true, ['video_call_enabled' => false]), 'video', 409],
            'audio disabled' => [$this->girl(true, ['audio_call_enabled' => false]), 'audio', 409],
            'paid host without a plan' => [$this->girl(true, ['host_call_plan_id' => null]), 'video', 409],
            // C8 (behaviour change): ineligible callees are indistinguishable from a missing one (generic 404, was 403).
            'unverified' => [$this->girl(true, ['is_verified' => false]), 'video', 404],
            'suspended' => [$this->girl(true, ['status' => 'suspended']), 'video', 404],
        ];
        $n = 0;
        foreach ($cases as $label => [$girl, $type, $status]) {
            $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => $type, 'callee_id' => $girl->id, 'idempotency_key' => 'qa-avail-'.str_pad((string) ++$n, 7, '0', STR_PAD_LEFT)])
                ->assertStatus($status, $label);
        }

        // The disabled type does not disable the other type.
        $videoOnly = $this->girl(true, ['audio_call_enabled' => false]);
        $this->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $videoOnly->id, 'idempotency_key' => 'qa-avail-ok00001'])->assertCreated();

        $this->assertSame(1, CallSession::query()->count());
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    public function test_creating_a_call_needs_exactly_one_minute_of_balance_and_charges_nothing_until_accept(): void
    {
        $girl = $this->girl();
        $poor = $this->boy(39);
        $this->actingAs($poor)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'qa-poor-0000001'])
            ->assertStatus(422)->assertJsonPath('required_coins', 40)->assertJsonPath('balance', 39);

        $exact = $this->boy(40);
        $this->actingAs($exact)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'qa-exact-000001'])->assertCreated();
        $this->assertSame(40, $this->coinBalance($exact));
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    // ================================================================== third parties and state guards

    public function test_a_third_user_cannot_act_on_someone_elses_call_and_nothing_changes(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->startVideoCall($boy, $girl)['call'];
        $id = $call['id'];
        $intruders = [$this->boy(1000), $this->girl()];

        $before = CallSession::query()->findOrFail($id)->getAttributes();
        foreach ($intruders as $intruder) {
            $this->actingAs($intruder)->getJson("/api/v1/calls/{$id}")->assertNotFound();
            foreach (['accept', 'reject', 'cancel', 'heartbeat', 'end', 'token'] as $action) {
                $this->actingAs($intruder)->postJson("/api/v1/calls/{$id}/{$action}")->assertNotFound();
            }
            $this->assertSame([], $this->actingAs($intruder)->getJson('/api/v1/calls')->json('data'));
        }
        $this->assertSame($before, CallSession::query()->findOrFail($id)->getAttributes());

        // Same against an ongoing call, which is where billing is at stake.
        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/accept")->assertOk();
        $ongoing = CallSession::query()->findOrFail($id)->getAttributes();
        $this->travelTo($this->t0->copy()->addSeconds(100));
        foreach ($intruders as $intruder) {
            foreach (['heartbeat', 'end', 'token', 'accept'] as $action) {
                $this->actingAs($intruder)->postJson("/api/v1/calls/{$id}/{$action}")->assertNotFound();
            }
        }
        $this->assertSame($ongoing, CallSession::query()->findOrFail($id)->getAttributes());
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'call_minute')->count());
    }

    public function test_only_the_callee_may_accept_or_reject_and_only_the_caller_may_cancel(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];

        $this->actingAs($boy)->postJson("/api/v1/calls/{$id}/accept")->assertForbidden();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$id}/reject")->assertForbidden();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/cancel")->assertForbidden();

        $this->assertSame('ringing', CallSession::query()->findOrFail($id)->status);
        $this->assertSame(1000, $this->coinBalance($boy));
    }

    public function test_paid_participants_cannot_obtain_a_token_while_ringing_and_can_after_accept(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];

        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/token")->assertStatus(409);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$id}/token")->assertStatus(409);

        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/accept")->assertOk()->assertJsonPath('data.rtc.uid', $girl->id);
        $this->postJson("/api/v1/calls/{$id}/token")->assertOk()->assertJsonPath('data.rtc.uid', $girl->id);

        $this->postJson("/api/v1/calls/{$id}/end")->assertOk();
        $this->postJson("/api/v1/calls/{$id}/token")->assertStatus(409);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$id}/token")->assertStatus(409);
    }

    public function test_a_double_accept_is_a_replay_and_charges_the_first_minute_once(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];

        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/accept")->assertOk();
        $this->postJson("/api/v1/calls/{$id}/accept")->assertOk()->assertJsonPath('data.call.status', 'ongoing');
        $this->travelTo($this->t0->copy()->addSeconds(10)); // before the prepay window opens at 20s
        $this->postJson("/api/v1/calls/{$id}/accept")->assertOk();

        $call = CallSession::query()->findOrFail($id);
        $this->assertSame(1, $call->billed_minutes);
        $this->assertSame(40, $call->coins_charged);
        $this->assertSame(960, $this->coinBalance($boy));
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'call_minute')->count());
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'call_minute_earning')->count());
        $this->assertSame(240, $this->earningsBalance($girl));
    }

    public function test_cancel_or_reject_after_accept_is_refused_and_the_call_keeps_running(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];
        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/accept")->assertOk();

        $this->actingAs($boy)->postJson("/api/v1/calls/{$id}/cancel")->assertStatus(409);
        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/reject")->assertStatus(409);

        $call = CallSession::query()->findOrFail($id);
        $this->assertSame('ongoing', $call->status);
        $this->assertNull($call->end_reason);
        $this->assertSame(960, $this->coinBalance($boy));
    }

    public function test_ring_timeout_then_accept_or_cancel_is_rejected_and_nothing_is_charged_and_one_missed_notification_is_written(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];

        $this->travelTo($this->t0->copy()->addSeconds(45)); // exactly the timeout
        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/accept")->assertStatus(409);
        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/accept")->assertStatus(409);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$id}/cancel")->assertStatus(409);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$id}/token")->assertStatus(409);

        $call = CallSession::query()->findOrFail($id);
        $this->assertSame('missed', $call->status);
        $this->assertSame('timeout', $call->end_reason);
        $this->assertNull($call->answered_at);
        $this->assertSame(0, $call->billed_minutes);
        $this->assertSame(1000, $this->coinBalance($boy));
        $this->assertSame(0, WalletLedgerEntry::query()->count());
        $this->assertSame(1, UserNotification::query()->where('user_id', $girl->id)->where('type', 'call.missed')->count());
        $this->assertSame(0, UserNotification::query()->where('user_id', $boy->id)->count());
    }

    public function test_accept_one_second_before_the_ring_timeout_still_connects(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];

        $this->travelTo($this->t0->copy()->addSeconds(44));
        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/accept")->assertOk()->assertJsonPath('data.call.status', 'ongoing');
        $this->assertSame(960, $this->coinBalance($boy));
    }

    public function test_accept_with_insufficient_balance_fails_the_call_without_charging(): void
    {
        $boy = $this->boy(40);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];
        WalletAccount::query()->where('user_id', $boy->id)->where('asset_type', 'coins')->update(['balance_units' => 10]);

        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/accept")->assertStatus(422)->assertJsonPath('required_coins', 40)->assertJsonPath('balance', 10);

        $call = CallSession::query()->findOrFail($id);
        $this->assertSame('failed', $call->status);
        $this->assertSame('insufficient_balance', $call->end_reason);
        $this->assertSame(0, $call->billed_minutes);
        $this->assertNull($call->answered_at);
        $this->assertSame(10, $this->coinBalance($boy));
        $this->assertSame(0, $this->earningsBalance($girl));
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    // ================================================================== billing arithmetic

    public function test_heartbeat_billing_prepays_exactly_at_the_lookahead_boundaries(): void
    {
        config(['agora.heartbeat_stale' => 100000]);
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->assertEquals($this->t0, $call->answered_at);
        $this->assertSame(1, $call->billed_minutes);

        // [elapsed seconds, expected minutes]: minute n+1 is prepaid once elapsed + 40s exceeds n x 60s (video: 40 coins, 240 paise).
        foreach ([[19, 1], [20, 1], [21, 2], [80, 2], [81, 3]] as [$elapsed, $minutes]) {
            $this->travelTo($this->t0->copy()->addSeconds($elapsed));
            $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()
                ->assertJsonPath('data.call.status', 'ongoing')
                ->assertJsonPath('data.call.billed_minutes', $minutes)
                ->assertJsonPath('data.call.coins_charged', 40 * $minutes);

            $row = $call->fresh();
            $this->assertSame($minutes, $row->billed_minutes, "billed minutes at +{$elapsed}s");
            $this->assertSame(40 * $minutes, $row->coins_charged, "coins at +{$elapsed}s");
            $this->assertSame(240 * $minutes, $row->host_earnings_paise, "host paise at +{$elapsed}s");
            $this->assertEquals($this->t0->copy()->addSeconds(60 * $minutes), $row->funded_until, "funded_until at +{$elapsed}s");
            $this->assertSame(1000 - 40 * $minutes, $this->coinBalance($boy));
            $this->assertSame(240 * $minutes, $this->earningsBalance($girl));
            $this->assertSame($minutes, WalletLedgerEntry::query()->where('reference_type', 'call_minute')->count());
            $this->assertSame($minutes, WalletLedgerEntry::query()->where('reference_type', 'call_minute_earning')->count());
        }

        // The host sees the same earnings; the caller never sees them.
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()->assertJsonPath('data.call.earnings.paise', 480); // minute 3 is prepaid but starts at +120 s, so the host sees 2 started minutes
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()->assertJsonPath('data.call.earnings', null);
    }

    public function test_repeated_heartbeats_inside_one_minute_never_double_charge(): void
    {
        config(['agora.heartbeat_stale' => 100000]);
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        foreach ([61, 61, 62, 70, 74] as $elapsed) {
            $this->travelTo($this->t0->copy()->addSeconds($elapsed));
            $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
            $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        }

        $this->assertSame(2, $call->fresh()->billed_minutes);
        $this->assertSame(920, $this->coinBalance($boy));
        $this->assertSame(2, WalletLedgerEntry::query()->where('reference_type', 'call_minute')->count());
    }

    public function test_after_a_ten_minute_gap_with_enough_balance_every_started_minute_is_billed(): void
    {
        config(['agora.heartbeat_stale' => 100000]);
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        $this->travelTo($this->t0->copy()->addSeconds(600));
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()->assertJsonPath('data.call.status', 'ongoing');

        // elapsed 600s = 10 full minutes done, minute 11 has started.
        $row = $call->fresh();
        $this->assertSame('ongoing', $row->status);
        $this->assertSame(11, $row->billed_minutes);
        $this->assertSame(440, $row->coins_charged);
        $this->assertSame(11 * 240, $row->host_earnings_paise);
        $this->assertEquals($this->t0->copy()->addSeconds(660), $row->funded_until);
        $this->assertSame(560, $this->coinBalance($boy));
        $this->assertSame(2640, $this->earningsBalance($girl));
        $this->assertSame(11, WalletLedgerEntry::query()->where('reference_type', 'call_minute')->count());
        $this->assertSame(11, WalletLedgerEntry::query()->where('reference_type', 'call_minute_earning')->count());
    }

    public function test_after_a_ten_minute_gap_with_insufficient_balance_the_call_ends_at_the_funded_horizon_with_only_affordable_minutes_billed(): void
    {
        config(['agora.heartbeat_stale' => 100000]);
        $boy = $this->boy(130); // minute 1 on accept (90 left), then minutes 2 and 3 (10 left); minute 4 cannot be paid
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        $this->travelTo($this->t0->copy()->addSeconds(600));
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()
            ->assertJsonPath('data.call.status', 'ended')
            ->assertJsonPath('data.call.end_reason', 'insufficient_balance');

        $row = $call->fresh();
        $this->assertSame('ended', $row->status);
        $this->assertSame('insufficient_balance', $row->end_reason);
        $this->assertSame(3, $row->billed_minutes);
        $this->assertSame(120, $row->coins_charged);
        $this->assertSame(720, $row->host_earnings_paise);
        $this->assertEquals($this->t0->copy()->addSeconds(180), $row->funded_until);
        $this->assertEquals($this->t0->copy()->addSeconds(180), $row->ended_at, 'a billable call never ends beyond its funded horizon');
        $this->assertSame(10, $this->coinBalance($boy));
        $this->assertSame(720, $this->earningsBalance($girl));
        $this->assertSame(3, WalletLedgerEntry::query()->where('reference_type', 'call_minute')->count());

        // Ended calls are final: more heartbeats, ends and a retry of the failing charge change nothing.
        $this->travelTo($this->t0->copy()->addSeconds(900));
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()->assertJsonPath('data.call.status', 'ended');
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        $this->assertSame(3, $call->fresh()->billed_minutes);
        $this->assertSame('insufficient_balance', $call->fresh()->end_reason);
        $this->assertSame(10, $this->coinBalance($boy));
    }

    public function test_funding_exactly_the_next_minute_ends_the_call_only_when_the_minute_after_is_due(): void
    {
        config(['agora.heartbeat_stale' => 100000]);
        $boy = $this->boy(80); // two minutes exactly
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        $this->travelTo($this->t0->copy()->addSeconds(60));
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()->assertJsonPath('data.call.status', 'ongoing')
            ->assertJsonPath('data.call.billing.balance', 0)->assertJsonPath('data.call.billing.low_balance', true);
        $this->assertSame(2, $call->fresh()->billed_minutes);

        $this->travelTo($this->t0->copy()->addSeconds(119));
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()->assertJsonPath('data.call.status', 'ongoing');

        // Exactly 120.000000s is still minute 2; the call ends once minute 3 has started and cannot be paid.
        $this->travelTo($this->t0->copy()->addSeconds(120));
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()->assertJsonPath('data.call.status', 'ongoing');
        $this->travelTo($this->t0->copy()->addSeconds(120)->addMillisecond());
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()->assertJsonPath('data.call.status', 'ended');
        $row = $call->fresh();
        $this->assertSame('insufficient_balance', $row->end_reason);
        $this->assertSame(2, $row->billed_minutes);
        $this->assertEquals($this->t0->copy()->addSeconds(120), $row->ended_at);
        $this->assertSame(0, $this->coinBalance($boy));
    }

    public function test_after_end_further_heartbeats_and_time_never_charge_again(): void
    {
        config(['agora.heartbeat_stale' => 100000]);
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        $this->travelTo($this->t0->copy()->addSeconds(100));
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk()->assertJsonPath('data.call.status', 'ended')->assertJsonPath('data.call.end_reason', 'hangup');
        $ended = $call->fresh();
        $this->assertSame(2, $ended->billed_minutes);
        $this->assertEquals($this->t0->copy()->addSeconds(100), $ended->ended_at);
        $balance = $this->coinBalance($boy);
        $earned = $this->earningsBalance($girl);

        $this->travelTo($this->t0->copy()->addSeconds(1000));
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()->assertJsonPath('data.call.status', 'ended');
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()->assertJsonPath('data.call.status', 'ended');
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/end")->assertOk()->assertJsonPath('data.call.end_reason', 'hangup');
        $this->artisan('calls:sweep')->assertSuccessful();

        $after = $call->fresh();
        $this->assertSame(2, $after->billed_minutes);
        $this->assertSame(80, $after->coins_charged);
        $this->assertEquals($ended->ended_at, $after->ended_at);
        $this->assertSame($ended->ended_by_user_id, $after->ended_by_user_id);
        $this->assertSame($balance, $this->coinBalance($boy));
        $this->assertSame($earned, $this->earningsBalance($girl));
        // The hang-up charges only the started minute 2 (no prepay, so nothing to refund); later events never charge again.
        $this->assertSame(2, WalletLedgerEntry::query()->where('reference_type', 'call_minute')->count());
        $this->assertSame(0, WalletLedgerEntry::query()->where('reference_type', 'call_minute_reversal')->count());
    }

    public function test_ending_after_the_grace_never_refunds_the_started_minute_and_ends_never_bill_beyond_it(): void
    {
        config(['agora.heartbeat_stale' => 100000]);
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl, 'audio');

        // 15 s: past the 10 s short-call grace, before any prepay of minute 2.
        $this->travelTo($this->t0->copy()->addSeconds(15));
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/end", ['reason' => 'hangup'])->assertOk();

        $row = $call->fresh();
        $this->assertSame(1, $row->billed_minutes);
        $this->assertSame(20, $row->coins_charged);
        $this->assertSame(120, $row->host_earnings_paise);
        $this->assertSame(980, $this->coinBalance($boy));
        $this->assertSame($girl->id, $row->ended_by_user_id);
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/end", ['reason' => 'nonsense'])->assertUnprocessable();
    }

    public function test_the_sweeper_command_applies_due_billing_timeouts_and_staleness_exactly_once(): void
    {
        config(['agora.heartbeat_stale' => 100000]);
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $boy2 = $this->boy(1000);
        $girl2 = $this->girl();
        $ringing = $this->startVideoCall($boy2, $girl2, 'call-key-000002')['call']['id'];

        $this->travelTo($this->t0->copy()->addSeconds(125));
        $this->artisan('calls:sweep')->assertSuccessful();
        $this->artisan('calls:sweep')->assertSuccessful();

        $this->assertSame(3, $call->fresh()->billed_minutes);
        $this->assertSame(880, $this->coinBalance($boy));
        $this->assertSame(3, WalletLedgerEntry::query()->where('reference_type', 'call_minute')->count());
        $this->assertSame('missed', CallSession::query()->findOrFail($ringing)->status);
        $this->assertSame(1000, $this->coinBalance($boy2));
        $this->assertSame(1, UserNotification::query()->where('user_id', $girl2->id)->where('type', 'call.missed')->count());
    }

    // ================================================================== staleness

    public function test_a_silent_participant_ends_the_call_as_connection_lost_and_only_minutes_up_to_the_last_sign_of_life_are_billed(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        $this->travelTo($this->t0->copy()->addSeconds(45));
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()->assertJsonPath('data.call.status', 'ongoing');
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();

        // 10 minutes of silence from both sides, then the caller's app comes back.
        $this->travelTo($this->t0->copy()->addSeconds(600));
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()->assertJsonPath('data.call.status', 'ended')->assertJsonPath('data.call.end_reason', 'connection_lost');

        // Minute 2 was prepaid at +45 s but starts at +60 s, after the last sign of life (+45 s = ended_at), so it is refunded.
        $row = $call->fresh();
        $this->assertSame(1, $row->billed_minutes);
        $this->assertSame(40, $row->coins_charged);
        $this->assertEquals($this->t0->copy()->addSeconds(45), $row->ended_at);
        $this->assertSame(960, $this->coinBalance($boy));
    }

    public function test_staleness_threshold_is_strictly_greater_than_sixty_seconds(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        $this->travelTo($this->t0->copy()->addSeconds(60));
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()->assertJsonPath('data.call.status', 'ongoing')->assertJsonPath('data.call.billed_minutes', 2);

        $this->travelTo($this->t0->copy()->addSeconds(61)); // the callee has been silent for 61s
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()->assertJsonPath('data.call.status', 'ended')->assertJsonPath('data.call.end_reason', 'connection_lost');
    }

    // ================================================================== free calls

    public function test_a_free_call_never_writes_ledger_rows_or_touches_any_wallet(): void
    {
        config(['agora.heartbeat_stale' => 100000]);
        $boy = $this->boy(0);
        $girl = $this->girl(false);

        $created = $this->startVideoCall($boy, $girl);
        $this->assertFalse($created['call']['is_billable']);
        $this->assertSame(0, $created['call']['rate_coins_per_minute']);
        $id = $created['call']['id'];
        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/accept")->assertOk()->assertJsonPath('data.call.billed_minutes', 0);

        $this->travelTo($this->t0->copy()->addSeconds(600));
        $this->actingAs($boy)->postJson("/api/v1/calls/{$id}/heartbeat")->assertOk()->assertJsonPath('data.call.status', 'ongoing')->assertJsonPath('data.call.billed_minutes', 0)->assertJsonPath('data.call.billing', null);
        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/end")->assertOk()->assertJsonPath('data.call.status', 'ended');

        $row = CallSession::query()->findOrFail($id);
        $this->assertSame(0, $row->billed_minutes);
        $this->assertSame(0, $row->coins_charged);
        $this->assertSame(0, $row->host_earnings_paise);
        $this->assertNull($row->funded_until);
        $this->assertSame(0, WalletLedgerEntry::query()->count());
        $this->assertSame(0, $this->earningsBalance($girl));
        $this->assertSame(0, $this->coinBalance($boy));
    }

    // ================================================================== busy rule

    public function test_a_host_or_caller_in_a_ringing_or_ongoing_call_is_busy_until_it_ends_or_the_ring_expires(): void
    {
        $boy1 = $this->boy(1000);
        $boy2 = $this->boy(1000);
        $girl1 = $this->girl();
        $girl2 = $this->girl();

        $first = $this->startVideoCall($boy1, $girl1, 'qa-busy-0000001')['call']['id'];

        // Same host, second caller.
        $this->actingAs($boy2)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl1->id, 'idempotency_key' => 'qa-busy-0000002'])->assertStatus(409);
        $this->postJson('/api/v1/calls', ['type' => 'audio', 'callee_id' => $girl1->id, 'idempotency_key' => 'qa-busy-0000003'])->assertStatus(409);
        // Same caller, second host.
        $this->actingAs($boy1)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl2->id, 'idempotency_key' => 'qa-busy-0000004'])->assertStatus(409);
        // Random pick cannot find a free host for boy2 when the only other host is busy elsewhere.
        $this->actingAs($boy2)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl2->id, 'idempotency_key' => 'qa-busy-0000005'])->assertCreated();
        $this->assertSame(2, CallSession::query()->count());

        // Ongoing is busy too.
        $this->actingAs($girl1)->postJson("/api/v1/calls/{$first}/accept")->assertOk();
        $boy3 = $this->boy(1000);
        $this->actingAs($boy3)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl1->id, 'idempotency_key' => 'qa-busy-0000006'])->assertStatus(409);

        // Ending frees both participants.
        $this->actingAs($boy1)->postJson("/api/v1/calls/{$first}/end")->assertOk();
        $this->actingAs($boy3)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl1->id, 'idempotency_key' => 'qa-busy-0000007'])->assertCreated();
        $this->assertSame(3, CallSession::query()->count());
    }

    public function test_an_expired_ring_no_longer_blocks_the_host_and_random_never_picks_a_busy_host(): void
    {
        $boy1 = $this->boy(1000);
        $boy2 = $this->boy(1000);
        $girl = $this->girl();
        $this->startVideoCall($boy1, $girl, 'qa-busy-1000001');

        $this->actingAs($boy2)->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'idempotency_key' => 'qa-busy-1000002'])->assertStatus(409);

        $this->travelTo($this->t0->copy()->addSeconds(46));
        $this->actingAs($boy2)->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'idempotency_key' => 'qa-busy-1000003'])->assertCreated()->assertJsonPath('data.call.peer.id', $girl->id);
        $this->assertSame('missed', CallSession::query()->where('caller_id', $boy1->id)->value('status'));
    }

    public function test_a_cancelled_or_rejected_ring_frees_the_host_immediately_and_leaves_no_charge(): void
    {
        $boy1 = $this->boy(1000);
        $boy2 = $this->boy(1000);
        $girl = $this->girl();
        $a = $this->startVideoCall($boy1, $girl, 'qa-busy-2000001')['call']['id'];
        $this->actingAs($boy1)->postJson("/api/v1/calls/{$a}/cancel")->assertOk()->assertJsonPath('data.call.status', 'cancelled');
        $this->actingAs($boy1)->postJson("/api/v1/calls/{$a}/cancel")->assertOk(); // replay

        $b = $this->startVideoCall($boy2, $girl, 'qa-busy-2000002')['call']['id'];
        $this->actingAs($girl)->postJson("/api/v1/calls/{$b}/reject")->assertOk()->assertJsonPath('data.call.status', 'rejected');
        $this->actingAs($girl)->postJson("/api/v1/calls/{$b}/accept")->assertStatus(409);

        $this->assertSame(0, WalletLedgerEntry::query()->count());
        $this->assertSame(0, UserNotification::query()->where('type', 'call.missed')->count());
    }

    // ================================================================== suspension mid-call

    public function test_suspended_caller_mid_call_is_rejected_by_the_middleware_and_the_call_is_ended_immediately_as_ineligible(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        $this->travelTo($this->t0->copy()->addSeconds(11)); // Past the 10 s short-call grace, so minute 1 stays charged.
        $boy->forceFill(['status' => 'suspended'])->save();

        // The suspended member is locked out of every call endpoint.
        foreach (['heartbeat', 'end', 'token'] as $action) {
            $this->actingAs($boy->fresh())->postJson("/api/v1/calls/{$call->id}/{$action}")->assertUnauthorized();
        }
        $this->actingAs($boy->fresh())->getJson("/api/v1/calls/{$call->id}")->assertUnauthorized();

        // C9 (behaviour change, was: "suspension alone does not end the call"): the first rejected request ends it as
        // `ineligible`, billed only for the started minute 1, so the host is told straight away.
        $row = $call->fresh();
        $this->assertSame('ended', $row->status);
        $this->assertSame('ineligible', $row->end_reason);
        $this->assertSame(1, $row->billed_minutes);
        $this->assertSame(960, $this->coinBalance($boy));
        $this->assertSame(240, $this->earningsBalance($girl));

        $this->travelTo($this->t0->copy()->addSeconds(100));
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()->assertJsonPath('data.call.status', 'ended')->assertJsonPath('data.call.end_reason', 'ineligible');
        $this->assertSame(960, $this->coinBalance($boy));
    }

    public function test_suspended_host_mid_call_is_rejected_and_the_call_ends_immediately_without_billing_beyond_minute_one(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        $this->travelTo($this->t0->copy()->addSeconds(11)); // Past the 10 s short-call grace, so minute 1 stays charged.
        $girl->forceFill(['status' => 'suspended'])->save();
        $this->actingAs($girl->fresh())->postJson("/api/v1/calls/{$call->id}/end")->assertUnauthorized();
        $this->actingAs($girl->fresh())->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertUnauthorized();

        // C9 (behaviour change): ended at once as `ineligible`; the caller sees it on the next poll.
        $this->travelTo($this->t0->copy()->addSeconds(30));
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()->assertJsonPath('data.call.status', 'ended')->assertJsonPath('data.call.end_reason', 'ineligible');

        $row = $call->fresh();
        $this->assertSame(1, $row->billed_minutes, 'a suspended host is not billed beyond minute one');
        $this->assertSame(960, $this->coinBalance($boy));
    }

    public function test_suspending_the_caller_while_ringing_makes_accept_fail_the_call_without_charging(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];
        $boy->forceFill(['status' => 'suspended'])->save();

        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/accept")->assertForbidden();

        $call = CallSession::query()->findOrFail($id);
        $this->assertSame('failed', $call->status);
        $this->assertSame('ineligible', $call->end_reason);
        $this->assertSame(1000, $this->coinBalance($boy));
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    public function test_call_endpoints_require_authentication_and_the_idempotency_key_replays_the_same_call(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $this->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'qa-auth-0000001'])->assertUnauthorized();
        $this->getJson('/api/v1/calls/1')->assertUnauthorized();

        $first = $this->startVideoCall($boy, $girl, 'qa-replay-000001')['call']['id'];
        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'qa-replay-000001'])->assertOk()->assertJsonPath('data.call.id', $first);
        $this->postJson('/api/v1/calls', ['type' => 'audio', 'callee_id' => $girl->id, 'idempotency_key' => 'qa-replay-000001'])->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        $this->assertSame(1, CallSession::query()->count());
        $this->assertInstanceOf(User::class, $boy);
    }
}
