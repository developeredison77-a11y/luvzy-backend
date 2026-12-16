<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Jobs\BroadcastMemberPresence;
use App\Models\CallSession;
use App\Models\NotificationAutomaticSetting;
use App\Models\NotificationDelivery;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Calls\CallService;
use App\Services\Calls\MissedCallPresenceGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** A girl who leaves three calls in a row unanswered is switched offline. */
final class MissedCallPresenceGuardTest extends TestCase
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

    public function test_three_missed_calls_in_a_row_switch_her_offline_and_tell_her(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();

        $onlineIds = fn (): array => collect($this->actingAs($boy)->getJson('/api/v1/home/explore?online_only=1')->assertOk()->json('data'))->pluck('id')->all();

        $this->missed($boy, $girl);
        $this->missed($boy, $girl);
        $this->assertSame('online', $girl->fresh()->presence_status, 'Two misses are not enough.');
        $this->assertContains($girl->id, $onlineIds());

        Event::fake([MemberPageUpdated::class]);
        $this->missed($boy, $girl);

        $this->assertSame('offline', $girl->fresh()->presence_status);
        // The guard goes through the presence recorder: one history row with the missed_calls source.
        $this->assertDatabaseHas('member_presence_changes', ['user_id' => $girl->id, 'from_status' => 'online', 'to_status' => 'offline', 'source' => 'missed_calls', 'admin_user_id' => null]);
        $this->assertDatabaseCount('member_presence_changes', 1);
        $notice = UserNotification::query()->where('user_id', $girl->id)->where('type', MissedCallPresenceGuard::NOTIFICATION_TYPE)->sole();
        $this->assertSame("You're offline", $notice->title);
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $girl->id && in_array('presence', $event->resources, true));
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === 0 && $event->audienceRole === 'boy');
        // The expired ring itself is announced to both, so her popup and his ringing screen close at once.
        foreach ([$boy->id, $girl->id] as $userId) {
            Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $userId && in_array('calls', $event->resources, true));
        }

        // Offline hosts cannot be called any more and leave the online list.
        $this->assertNotContains($girl->id, $onlineIds());
        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => $this->key()])
            ->assertStatus(409)->assertJsonPath('message', 'This host is offline right now.');
    }

    public function test_the_auto_offline_creates_exactly_one_inbox_entry_the_offline_alert_when_her_switch_is_on(): void
    {
        NotificationAutomaticSetting::current()->forceFill(['master_enabled' => true])->save();
        $boy = $this->boy(1000);
        $girl = $this->girl();

        foreach (range(1, 3) as $ignored) {
            $this->missed($boy, $girl);
        }

        $this->assertSame('offline', $girl->fresh()->presence_status);
        $this->assertSame(1, UserNotification::query()->where('user_id', $girl->id)->where('type', 'host.offline_alert')->count());
        $this->assertSame(0, UserNotification::query()->where('user_id', $girl->id)->where('type', MissedCallPresenceGuard::NOTIFICATION_TYPE)->count());
        $this->assertSame(1, NotificationDelivery::query()->where('user_id', $girl->id)->where('template_key', 'host_offline_alert')->count());
    }

    public function test_the_old_auto_offline_notice_stays_when_the_offline_alert_will_not_be_sent(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $girl->profile->forceFill(['offline_alerts_enabled' => false])->save();

        foreach (range(1, 3) as $ignored) {
            $this->missed($boy, $girl);
        }

        $this->assertSame('offline', $girl->fresh()->presence_status);
        $this->assertSame(0, UserNotification::query()->where('user_id', $girl->id)->where('type', 'host.offline_alert')->count());
        $this->assertSame(1, UserNotification::query()->where('user_id', $girl->id)->where('type', MissedCallPresenceGuard::NOTIFICATION_TYPE)->count());
    }

    public function test_the_missed_calls_may_come_from_different_boys_and_through_the_live_sweeper(): void
    {
        $girl = $this->girl();
        foreach ([$this->boy(1000), $this->boy(1000), $this->boy(1000)] as $boy) {
            $this->startVideoCall($boy, $girl, $this->key());
            $this->travel(46)->seconds();
            app(CallService::class)->sweep();
        }

        $this->assertSame(3, CallSession::query()->where('status', CallSession::STATUS_MISSED)->count());
        $this->assertSame('offline', $girl->fresh()->presence_status);
    }

    public function test_three_declines_in_a_row_switch_her_offline_tell_her_and_reset_the_run(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        Event::fake([MemberPageUpdated::class]);

        $this->declined($boy, $girl);
        $this->declined($boy, $girl);
        $this->assertSame('online', $girl->fresh()->presence_status);
        $this->assertSame(2, $girl->fresh()->missed_call_streak);
        $this->declined($boy, $girl);

        $girl = $girl->fresh();
        $this->assertSame('offline', $girl->presence_status);
        $this->assertSame(0, $girl->missed_call_streak);
        $notice = UserNotification::query()->where('user_id', $girl->id)->where('type', MissedCallPresenceGuard::NOTIFICATION_TYPE)->sole();
        $this->assertSame("You're offline", $notice->title);
        $this->assertSame("You declined or missed 3 calls in a row, so we set you offline. Go online again when you're ready to take calls.", $notice->message);
        // Her own apps learn why (the app shows the toast) as well as that presence changed.
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $girl->id && in_array('host_auto_offline', $event->resources, true));
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $girl->id && in_array('presence', $event->resources, true));
    }

    public function test_ending_a_ringing_call_as_the_callee_counts_as_a_decline_and_one_call_is_singular(): void
    {
        config(['agora.host_auto_offline_after_missed' => 1]);
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl, $this->key())['call']['id'];
        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/end")->assertOk();

        $this->assertSame(CallSession::STATUS_REJECTED, CallSession::query()->findOrFail($id)->status);
        $this->assertSame('offline', $girl->fresh()->presence_status);
        $notice = UserNotification::query()->where('user_id', $girl->id)->where('type', MissedCallPresenceGuard::NOTIFICATION_TYPE)->sole();
        $this->assertStringContainsString('You declined or missed 1 call in a row', (string) $notice->message);
    }

    public function test_answering_a_call_resets_the_run(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();

        $this->declined($boy, $girl);
        $this->declined($boy, $girl);
        $call = $this->answeredCall($boy, $girl, 'video', $this->key());
        $this->assertSame(0, $girl->fresh()->missed_call_streak);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end", ['reason' => 'hangup'])->assertOk();
        $this->declined($boy, $girl);
        $this->declined($boy, $girl);
        $this->assertSame('online', $girl->fresh()->presence_status);

        $this->missed($boy, $girl);
        $this->assertSame('offline', $girl->fresh()->presence_status);
    }

    public function test_declines_and_expiries_count_together(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();

        $this->declined($boy, $girl);
        $this->missed($boy, $girl);
        $this->assertSame('online', $girl->fresh()->presence_status);
        $this->declined($boy, $girl);
        $this->assertSame('offline', $girl->fresh()->presence_status);
    }

    public function test_threshold_zero_turns_the_rule_off(): void
    {
        config(['agora.host_auto_offline_after_missed' => 0]);
        $boy = $this->boy(1000);
        $girl = $this->girl();
        foreach (range(1, 4) as $i) {
            $this->missed($boy, $girl);
        }
        $this->assertSame('online', $girl->fresh()->presence_status);
        $this->assertSame(0, $girl->fresh()->missed_call_streak);
    }

    public function test_the_threshold_is_configurable_and_named_in_the_notice(): void
    {
        config(['agora.host_auto_offline_after_missed' => 2]);
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $this->declined($boy, $girl);
        $this->missed($boy, $girl);

        $this->assertSame('offline', $girl->fresh()->presence_status);
        $notice = UserNotification::query()->where('user_id', $girl->id)->where('type', MissedCallPresenceGuard::NOTIFICATION_TYPE)->sole();
        $this->assertStringContainsString('You declined or missed 2 calls in a row', (string) $notice->message);
    }

    public function test_other_ringing_calls_end_and_the_presence_broadcast_is_queued_on_auto_offline(): void
    {
        Queue::fake([BroadcastMemberPresence::class]);
        $girl = $this->girl();
        $boy = $this->boy(1000);
        $other = $this->boy(1000);
        $this->declined($boy, $girl);
        $this->declined($boy, $girl);
        $id = $this->startVideoCall($boy, $girl, $this->key())['call']['id'];
        // A second ring that is still waiting (a girl is normally busy while one rings, so the row is made directly).
        $ringing = CallSession::query()->forceCreate([
            'caller_id' => $other->id, 'callee_id' => $girl->id, 'type' => 'video', 'mode' => 'direct',
            'status' => CallSession::STATUS_RINGING, 'ring_expires_at' => now()->addSeconds(30),
            'idempotency_key' => $this->key(), 'channel_name' => 'ch-second-'.$this->keys,
        ])->id;
        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/reject")->assertOk();

        $this->assertSame('offline', $girl->fresh()->presence_status);
        $this->assertSame(CallSession::STATUS_FAILED, CallSession::query()->findOrFail($ringing)->status);
        Queue::assertPushed(BroadcastMemberPresence::class);
    }

    public function test_two_expiries_of_the_same_call_count_once(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl, $this->key())['call']['id'];
        $this->travel(46)->seconds();
        // The caller's poll, the callee's poll and the sweeper all apply the same timeout.
        $this->actingAs($boy)->getJson("/api/v1/calls/{$id}")->assertOk();
        $this->actingAs($girl)->getJson("/api/v1/calls/{$id}")->assertOk();
        app(CallService::class)->sweep();
        app(CallService::class)->sweep();

        $this->assertSame(1, $girl->fresh()->missed_call_streak);
    }

    public function test_calls_the_caller_cancelled_neither_count_nor_break_the_run(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();

        $this->missed($boy, $girl);
        $id = $this->startVideoCall($boy, $girl, $this->key())['call']['id'];
        $this->actingAs($boy)->postJson("/api/v1/calls/{$id}/cancel")->assertOk();
        $this->missed($boy, $girl);
        $this->assertSame('online', $girl->fresh()->presence_status);

        $this->missed($boy, $girl);
        $this->assertSame('offline', $girl->fresh()->presence_status);
    }

    public function test_going_online_herself_resets_the_run(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $this->missed($boy, $girl);
        $this->missed($boy, $girl);
        $this->assertSame(2, $girl->fresh()->missed_call_streak);

        $this->actingAs($girl->fresh())->patchJson('/api/v1/home/presence', ['online' => true])->assertOk()->assertJsonPath('online', true);
        $this->assertSame(0, $girl->fresh()->missed_call_streak);

        $this->missed($boy, $girl);
        $this->missed($boy, $girl);
        $this->assertSame('online', $girl->fresh()->presence_status);
        $this->missed($boy, $girl);
        $this->assertSame('offline', $girl->fresh()->presence_status);
    }

    public function test_after_an_auto_offline_and_going_online_again_it_takes_three_new_misses(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $this->missed($boy, $girl);
        $this->missed($boy, $girl);
        $this->missed($boy, $girl);
        $this->assertSame('offline', $girl->fresh()->presence_status);

        $this->actingAs($girl->fresh())->patchJson('/api/v1/home/presence', ['online' => true])->assertOk();
        $this->missed($boy, $girl);
        $this->missed($boy, $girl);
        $this->assertSame('online', $girl->fresh()->presence_status);
        $this->missed($boy, $girl);
        $this->assertSame('offline', $girl->fresh()->presence_status);
        $this->assertSame(2, UserNotification::query()->where('user_id', $girl->id)->where('type', MissedCallPresenceGuard::NOTIFICATION_TYPE)->count());
    }

    public function test_a_girl_who_is_already_offline_is_left_alone(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $this->missed($boy, $girl);
        $this->missed($boy, $girl);
        $id = $this->startVideoCall($boy, $girl, $this->key())['call']['id'];
        // She switches offline herself while the third call is ringing: the ring is closed at once (not a miss), so the guard never runs.
        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => false])->assertOk();
        $this->travel(46)->seconds();
        app(CallService::class)->sweep();

        $this->assertSame(CallSession::STATUS_FAILED, CallSession::query()->findOrFail($id)->status);
        $this->assertSame('offline', $girl->fresh()->presence_status);
        $this->assertSame(0, UserNotification::query()->where('user_id', $girl->id)->where('type', MissedCallPresenceGuard::NOTIFICATION_TYPE)->count());
    }

    private function declined(User $boy, User $girl): void
    {
        $id = $this->startVideoCall($boy, $girl, $this->key())['call']['id'];
        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/reject")->assertOk();
    }

    private function missed(User $boy, User $girl, bool $check = true): CallSession
    {
        $id = $this->startVideoCall($boy, $girl, $this->key())['call']['id'];
        $this->travel(46)->seconds();
        if ($check) {
            // Reading the call applies the ring timeout, exactly as either app's poll does.
            $this->actingAs($boy)->getJson("/api/v1/calls/{$id}")->assertOk()->assertJsonPath('data.call.status', 'missed');
        } else {
            CallSession::query()->whereKey($id)->update(['status' => CallSession::STATUS_MISSED, 'end_reason' => 'timeout', 'ended_at' => now()]);
        }

        return CallSession::query()->findOrFail($id);
    }

    private function key(): string
    {
        return 'call-key-'.str_pad((string) ++$this->keys, 6, '0', STR_PAD_LEFT);
    }
}
