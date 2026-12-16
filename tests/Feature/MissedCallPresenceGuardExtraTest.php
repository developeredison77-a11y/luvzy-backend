<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallSession;
use App\Models\NotificationAutomaticSetting;
use App\Models\NotificationDelivery;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Calls\CallService;
use App\Services\Calls\MissedCallPresenceGuard;
use App\Services\Notifications\AutomaticNotificationKeys;
use App\Services\Notifications\PolicyDecision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** Independent-verification extras for the auto-offline-after-missed-calls rule. */
final class MissedCallPresenceGuardExtraTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private int $keys = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->bootCallFixtures();
        // These tests cover the guard's own call.auto_offline notice. That notice steps aside for the "you are offline" alert, so the automatic notifications master switch is off here.
        NotificationAutomaticSetting::current()->forceFill(['master_enabled' => false])->save();
    }

    private function key(): string
    {
        return 'extra-key-'.str_pad((string) ++$this->keys, 6, '0', STR_PAD_LEFT);
    }

    private function notices(User $girl): int
    {
        return UserNotification::query()->where('user_id', $girl->id)->where('type', MissedCallPresenceGuard::NOTIFICATION_TYPE)->count();
    }

    private function ring(User $boy, User $girl): int
    {
        return (int) $this->startVideoCall($boy, $girl, $this->key())['call']['id'];
    }

    private function missedRow(User $boy, User $girl): CallSession
    {
        return CallSession::query()->forceCreate([
            'caller_id' => $boy->id, 'callee_id' => $girl->id, 'type' => 'video', 'mode' => 'direct',
            'status' => CallSession::STATUS_MISSED, 'end_reason' => 'timeout', 'ended_at' => now(),
            'idempotency_key' => $this->key(), 'channel_name' => 'ch-m-'.$this->keys,
        ]);
    }

    private function expiredRing(User $boy, User $girl): CallSession
    {
        return CallSession::query()->forceCreate([
            'caller_id' => $boy->id, 'callee_id' => $girl->id, 'type' => 'video', 'mode' => 'direct',
            'status' => CallSession::STATUS_RINGING, 'ring_expires_at' => now()->subSecond(),
            'idempotency_key' => $this->key(), 'channel_name' => 'ch-e-'.$this->keys,
        ]);
    }

    private function delivery(User $girl, CallSession $call, string $reason): void
    {
        NotificationDelivery::query()->create([
            'user_id' => $girl->id, 'template_key' => AutomaticNotificationKeys::INCOMING_CALL, 'source' => NotificationDelivery::SOURCE_AUTOMATIC,
            'in_app_status' => NotificationDelivery::IN_APP_NONE, 'push_status' => NotificationDelivery::PUSH_SKIPPED,
            'skip_reason' => $reason, 'call_session_id' => $call->id,
        ]);
    }

    public function test_a_decline_followed_by_the_sweeper_on_the_same_call_counts_once(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $id = $this->ring($boy, $girl);
        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/reject")->assertOk();
        $this->travel(46)->seconds();
        app(CallService::class)->sweep();
        $this->actingAs($boy)->getJson("/api/v1/calls/{$id}")->assertOk();

        $this->assertSame(CallSession::STATUS_REJECTED, CallSession::query()->findOrFail($id)->status);
        $this->assertSame(1, $girl->fresh()->missed_call_streak);
    }

    public function test_an_expiry_followed_by_a_late_decline_counts_once(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $id = $this->ring($boy, $girl);
        $this->travel(46)->seconds();
        app(CallService::class)->sweep();
        $this->assertSame(1, $girl->fresh()->missed_call_streak);

        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/reject")->assertStatus(409);
        $this->assertSame(CallSession::STATUS_MISSED, CallSession::query()->findOrFail($id)->status);
        $this->assertSame(1, $girl->fresh()->missed_call_streak);
    }

    public function test_a_decline_replay_counts_once(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $id = $this->ring($boy, $girl);
        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/reject")->assertOk();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/reject")->assertOk();

        $this->assertSame(1, $girl->fresh()->missed_call_streak);
    }

    public function test_threshold_one_switches_her_offline_on_the_first_decline_and_on_the_first_expiry(): void
    {
        config(['agora.host_auto_offline_after_missed' => 1]);
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $id = $this->ring($boy, $girl);
        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/reject")->assertOk();

        $this->assertSame('offline', $girl->fresh()->presence_status);
        $this->assertSame(0, $girl->fresh()->missed_call_streak);
        $this->assertSame(1, $this->notices($girl));

        $other = $this->girl();
        $this->ring($boy, $other);
        $this->travel(46)->seconds();
        app(CallService::class)->sweep();
        $this->assertSame('offline', $other->fresh()->presence_status);
        $this->assertSame(1, $this->notices($other));
    }

    public function test_the_run_survives_across_different_callers_and_call_types_for_declines(): void
    {
        $girl = $this->girl();
        foreach ([$this->boy(1000), $this->boy(1000), $this->boy(1000)] as $i => $boy) {
            $id = (int) $this->startVideoCall($boy, $girl, $this->key(), $i === 1 ? 'audio' : 'video')['call']['id'];
            $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/reject")->assertOk();
            $this->assertSame($i < 2 ? 'online' : 'offline', $girl->fresh()->presence_status);
        }
        $this->assertSame(1, $this->notices($girl));
    }

    public function test_a_boy_callee_never_counts_through_the_real_sweeper(): void
    {
        $boy = $this->boy(1000);
        $other = $this->person('boy', ['presence_status' => 'online']);
        foreach (range(1, 4) as $i) {
            $this->expiredRing($boy, $other);
        }
        app(CallService::class)->sweep();

        $this->assertSame(4, CallSession::query()->where('callee_id', $other->id)->where('status', CallSession::STATUS_MISSED)->count());
        $this->assertSame('online', $other->fresh()->presence_status);
        $this->assertSame(0, (int) $other->fresh()->missed_call_streak);
        $this->assertSame(0, $this->notices($other));
    }

    public function test_an_already_offline_girl_is_neither_counted_nor_notified_when_the_third_call_expires(): void
    {
        $girl = $this->girl(true, ['presence_status' => 'offline', 'missed_call_streak' => 2]);
        $boy = $this->boy(1000);
        $call = $this->expiredRing($boy, $girl);
        app(CallService::class)->sweep();

        $this->assertSame(CallSession::STATUS_MISSED, $call->fresh()->status);
        $this->assertSame('offline', $girl->fresh()->presence_status);
        $this->assertSame(2, (int) $girl->fresh()->missed_call_streak);
        $this->assertSame(0, $this->notices($girl));
    }

    public function test_a_policy_denied_ring_out_counts_when_she_was_active_during_the_ring(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $girl->forceFill(['last_seen_at' => now()])->save();
        $call = $this->missedRow($boy, $girl);
        $this->delivery($girl, $call, PolicyDecision::MASTER_OFF);
        $this->assertFalse(DB::transaction(fn (): bool => app(MissedCallPresenceGuard::class)->recordMiss($call, true)));
        $this->assertSame(1, (int) $girl->fresh()->missed_call_streak, 'The ring still reached her open app.');
    }

    public function test_a_miss_whose_incoming_push_was_policy_denied_and_with_no_activity_does_not_count_but_other_skips_do(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $girl->forceFill(['last_seen_at' => now()->subHour()])->save();
        foreach ([PolicyDecision::MASTER_OFF, PolicyDecision::TYPE_OFF, PolicyDecision::AUDIENCE_OFF, PolicyDecision::USER_OVERRIDE] as $reason) {
            $call = $this->missedRow($boy, $girl);
            $this->delivery($girl, $call, $reason);
            $this->assertFalse(DB::transaction(fn (): bool => app(MissedCallPresenceGuard::class)->recordMiss($call, true)), $reason);
            $this->assertSame(0, (int) $girl->fresh()->missed_call_streak, $reason);
        }

        $girl->forceFill(['last_seen_at' => now()])->save();
        $call = $this->missedRow($boy, $girl);
        $this->delivery($girl, $call, 'no_device');
        DB::transaction(fn (): bool => app(MissedCallPresenceGuard::class)->recordMiss($call, true));
        $this->assertSame(1, (int) $girl->fresh()->missed_call_streak);
    }

    public function test_a_policy_denied_decline_still_counts_because_she_saw_and_refused_the_ring(): void
    {
        // Documents the existing decision: only a ring-out ($ringedOut = true) is discounted by a policy-denied push.
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->missedRow($boy, $girl);
        $this->delivery($girl, $call, PolicyDecision::MASTER_OFF);
        DB::transaction(fn (): bool => app(MissedCallPresenceGuard::class)->recordMiss($call, false));
        $this->assertSame(1, (int) $girl->fresh()->missed_call_streak);
    }

    public function test_a_failed_accept_for_lack_of_balance_does_not_reset_the_run_or_count(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl(true, ['missed_call_streak' => 2]);
        $id = $this->ring($boy, $girl);
        $this->fund($boy, 0);
        $response = $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/accept");

        $this->assertNotSame(200, $response->status());
        $this->assertNotSame(CallSession::STATUS_ONGOING, CallSession::query()->findOrFail($id)->status);
        $this->assertSame(2, (int) $girl->fresh()->missed_call_streak);
        $this->assertSame('online', $girl->fresh()->presence_status);
    }

    public function test_a_call_failed_before_the_ring_ends_does_not_count_when_the_sweeper_runs(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl(true, ['missed_call_streak' => 2]);
        $id = $this->ring($boy, $girl);
        CallSession::query()->whereKey($id)->update(['status' => CallSession::STATUS_FAILED, 'end_reason' => 'admin_ended']);
        $this->travel(46)->seconds();
        app(CallService::class)->sweep();

        $this->assertSame(2, (int) $girl->fresh()->missed_call_streak);
        $this->assertSame('online', $girl->fresh()->presence_status);
    }
}
