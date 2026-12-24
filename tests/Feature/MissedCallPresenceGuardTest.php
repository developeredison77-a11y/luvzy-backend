<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Jobs\BroadcastMemberPresence;
use App\Jobs\SendNotificationPush;
use App\Models\CallSession;
use App\Models\NotificationAutomaticSetting;
use App\Models\NotificationDelivery;
use App\Models\PushDevice;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Calls\CallService;
use App\Services\Calls\MissedCallPresenceGuard;
use App\Services\Notifications\NotificationPushPayload;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** A girl whose last three incoming calls all ring out unanswered (any callers, the same one included) is switched offline. */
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
        $this->seed(NotificationTemplateSeeder::class);
        config(['services.fcm.enabled' => true]);
        Cache::flush();
    }

    public function test_three_ring_outs_switch_her_offline_and_tell_her(): void
    {
        [$a, $b, $c] = $this->boys(3);
        $girl = $this->girl();

        $onlineIds = fn (): array => collect($this->actingAs($a)->getJson('/api/v1/home/explore?online_only=1')->assertOk()->json('data'))->pluck('id')->all();

        $this->missed($a, $girl);
        $this->missed($b, $girl);
        $this->assertSame('online', $girl->fresh()->presence_status, 'Two callers are not enough.');
        $this->assertContains($girl->id, $onlineIds());

        Event::fake([MemberPageUpdated::class]);
        $this->missed($c, $girl);

        $girl = $girl->fresh();
        $this->assertSame('offline', $girl->presence_status);
        $this->assertSame(0, $girl->missed_call_streak);
        $this->assertNull($girl->missed_call_streak_callers);
        // The guard goes through the presence recorder: one history row with the missed_calls source.
        $this->assertDatabaseHas('member_presence_changes', ['user_id' => $girl->id, 'from_status' => 'online', 'to_status' => 'offline', 'source' => 'missed_calls', 'admin_user_id' => null]);
        $this->assertDatabaseCount('member_presence_changes', 1);
        $notice = UserNotification::query()->where('user_id', $girl->id)->where('type', MissedCallPresenceGuard::NOTIFICATION_TYPE)->sole();
        $this->assertSame("You're offline", $notice->title);
        $this->assertSame("You missed 3 calls in a row, so we set you offline. Go online when you're ready to take calls.", $notice->message);
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $girl->id && in_array('presence', $event->resources, true));
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $girl->id && in_array('host_auto_offline', $event->resources, true));
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === 0 && $event->audienceRole === 'boy');
        // The expired ring itself is announced to both, so her popup and his ringing screen close at once.
        foreach ([$c->id, $girl->id] as $userId) {
            Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $userId && in_array('calls', $event->resources, true));
        }

        // Offline hosts cannot be called any more and leave the online list.
        $this->assertNotContains($girl->id, $onlineIds());
        $this->actingAs($a)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => $this->key()])
            ->assertStatus(409)->assertJsonPath('message', 'This host is offline right now.');
    }

    public function test_one_boy_ringing_out_three_times_switches_her_offline(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();

        $this->missed($boy, $girl);
        $this->missed($boy, $girl);
        $girl = $girl->fresh();
        $this->assertSame('online', $girl->presence_status);
        $this->assertSame(2, $girl->missed_call_streak);
        $this->assertSame([$boy->id, $boy->id], $girl->missed_call_streak_callers);

        $this->missed($boy, $girl);
        $girl = $girl->fresh();
        $this->assertSame('offline', $girl->presence_status);
        $this->assertSame(0, $girl->missed_call_streak);
        $this->assertNull($girl->missed_call_streak_callers);
    }

    public function test_the_same_boy_twice_and_another_boy_make_a_streak_of_three(): void
    {
        [$a, $b] = $this->boys(2);
        $girl = $this->girl();

        $this->missed($a, $girl);
        $this->missed($a, $girl);
        $this->missed($b, $girl);

        $this->assertSame('offline', $girl->fresh()->presence_status);
    }

    public function test_two_ring_outs_then_an_answer_reset_the_run(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $this->missed($boy, $girl);
        $this->missed($boy, $girl);
        $call = $this->answeredCall($boy, $girl, 'video', $this->key());
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end", ['reason' => 'hangup'])->assertOk();

        $this->missed($boy, $girl);
        $this->missed($boy, $girl);
        $this->assertSame('online', $girl->fresh()->presence_status, 'The answer started a new run: two more are not enough.');
        $this->missed($boy, $girl);
        $this->assertSame('offline', $girl->fresh()->presence_status);
    }

    public function test_a_boy_cannot_call_her_after_the_auto_offline_and_her_other_ringing_call_ends(): void
    {
        $boy = $this->boy(1000);
        $other = $this->boy(1000);
        $girl = $this->girl();
        $this->missed($boy, $girl);
        $this->missed($boy, $girl);
        $id = $this->startVideoCall($boy, $girl, $this->key())['call']['id'];
        $ringing = CallSession::query()->forceCreate([
            'caller_id' => $other->id, 'callee_id' => $girl->id, 'type' => 'audio', 'mode' => 'direct',
            'status' => CallSession::STATUS_RINGING, 'ring_expires_at' => now()->addSeconds(100),
            'idempotency_key' => $this->key(), 'channel_name' => 'ch-other-'.$this->keys,
        ])->id;
        $this->travel(46)->seconds();
        $this->actingAs($boy)->getJson("/api/v1/calls/{$id}")->assertOk()->assertJsonPath('data.call.status', 'missed');

        $this->assertSame('offline', $girl->fresh()->presence_status);
        $this->assertSame(CallSession::STATUS_FAILED, CallSession::query()->findOrFail($ringing)->status);
        foreach ([$boy, $other] as $caller) {
            $this->actingAs($caller)->postJson('/api/v1/calls', ['type' => 'audio', 'callee_id' => $girl->id, 'idempotency_key' => $this->key()])
                ->assertStatus(409)->assertJsonPath('message', 'This host is offline right now.');
        }
    }

    public function test_with_offline_alerts_on_she_gets_one_in_app_notice_and_one_push_with_the_reason_and_no_generic_alert(): void
    {
        Queue::fake([SendNotificationPush::class, BroadcastMemberPresence::class]);
        $girl = $this->girl();
        $this->device($girl);

        foreach ($this->boys(3) as $boy) {
            $this->missed($boy, $girl);
        }

        $this->assertSame('offline', $girl->fresh()->presence_status);
        $notice = UserNotification::query()->where('user_id', $girl->id)->where('type', MissedCallPresenceGuard::NOTIFICATION_TYPE)->sole();
        $this->assertSame(MissedCallPresenceGuard::NOTIFICATION_TYPE, $notice->type);
        $this->assertSame("You're offline", $notice->title);
        $this->assertSame("You missed 3 calls in a row, so we set you offline. Go online when you're ready to take calls.", $notice->message);
        $this->assertSame('/home', $notice->data['link']);
        $this->assertSame(0, NotificationDelivery::query()->where('user_id', $girl->id)->where('template_key', 'host_offline_alert')->count());
        $delivery = NotificationDelivery::query()->where('user_id', $girl->id)->where('template_key', 'host_auto_offline')->sole();
        $this->assertSame('queued', $delivery->push_status);
        Queue::assertPushed(SendNotificationPush::class, fn ($job): bool => $job->deliveryIds === [$delivery->id]);

        $push = app(NotificationPushPayload::class)->forDelivery($delivery->load('notification'), $delivery->notification, true);
        $this->assertSame("You're offline", $push['data']['t']);
        $this->assertSame($notice->message, $push['data']['b']);
        $this->assertSame('/home', $push['data']['link']);
        $this->assertSame('system', $push['data']['display']);
    }

    public function test_with_offline_alerts_off_she_gets_the_same_in_app_notice_and_no_push(): void
    {
        Queue::fake([SendNotificationPush::class, BroadcastMemberPresence::class]);
        $girl = $this->girl();
        $this->device($girl);
        $girl->profile->forceFill(['offline_alerts_enabled' => false])->save();

        foreach ($this->boys(3) as $boy) {
            $this->missed($boy, $girl);
        }

        $this->assertSame('offline', $girl->fresh()->presence_status);
        $notice = UserNotification::query()->where('user_id', $girl->id)->where('type', MissedCallPresenceGuard::NOTIFICATION_TYPE)->sole();
        $this->assertSame(MissedCallPresenceGuard::NOTIFICATION_TYPE, $notice->type);
        $this->assertSame("You missed 3 calls in a row, so we set you offline. Go online when you're ready to take calls.", $notice->message);
        $delivery = NotificationDelivery::query()->where('user_id', $girl->id)->where('template_key', 'host_auto_offline')->sole();
        $this->assertSame('skipped', $delivery->push_status);
        $this->assertSame('offline_alerts_off', $delivery->skip_reason);
        Queue::assertNotPushed(SendNotificationPush::class, fn ($job): bool => in_array($delivery->id, $job->deliveryIds, true));
    }

    public function test_when_the_admin_policy_refuses_the_automatic_type_the_in_app_notice_still_arrives(): void
    {
        Queue::fake([SendNotificationPush::class, BroadcastMemberPresence::class]);
        NotificationAutomaticSetting::current()->forceFill(['master_enabled' => false])->save();
        $girl = $this->girl();
        $this->device($girl);

        foreach ($this->boys(3) as $boy) {
            $this->missed($boy, $girl);
        }

        $notice = UserNotification::query()->where('user_id', $girl->id)->where('type', MissedCallPresenceGuard::NOTIFICATION_TYPE)->sole();
        $this->assertSame(MissedCallPresenceGuard::NOTIFICATION_TYPE, $notice->type);
        $this->assertSame("You missed 3 calls in a row, so we set you offline. Go online when you're ready to take calls.", $notice->message);
        $this->assertSame(0, NotificationDelivery::query()->where('template_key', 'host_auto_offline')->where('push_status', 'queued')->count());
    }

    public function test_a_recent_admin_offline_alert_does_not_swallow_the_auto_offline_notice(): void
    {
        Queue::fake([SendNotificationPush::class, BroadcastMemberPresence::class]);
        $girl = $this->girl();
        Cache::put('host-presence-alert:offline:'.$girl->id, now()->timestamp, 600);

        foreach ($this->boys(3) as $boy) {
            $this->missed($boy, $girl);
        }

        $this->assertSame(1, UserNotification::query()->where('user_id', $girl->id)->where('type', MissedCallPresenceGuard::NOTIFICATION_TYPE)->count());
    }

    public function test_the_missed_calls_may_come_through_the_live_sweeper(): void
    {
        $girl = $this->girl();
        foreach ($this->boys(3) as $boy) {
            $this->startVideoCall($boy, $girl, $this->key());
            $this->travel(46)->seconds();
            app(CallService::class)->sweep();
        }

        $this->assertSame(3, CallSession::query()->where('status', CallSession::STATUS_MISSED)->count());
        $this->assertSame('offline', $girl->fresh()->presence_status);
    }

    public function test_declines_are_neutral_they_neither_count_nor_reset(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $girl->forceFill(['missed_call_streak' => 1, 'missed_call_streak_callers' => [999]])->save();

        foreach (range(1, 3) as $ignored) {
            $this->declined($boy, $girl);
        }

        $girl = $girl->fresh();
        $this->assertSame('online', $girl->presence_status);
        $this->assertSame(1, $girl->missed_call_streak);
        $this->assertSame([999], $girl->missed_call_streak_callers);
        $this->assertSame(0, UserNotification::query()->where('user_id', $girl->id)->where('type', MissedCallPresenceGuard::NOTIFICATION_TYPE)->count());
    }

    public function test_a_decline_between_ring_outs_changes_nothing(): void
    {
        [$a, $b, $c] = $this->boys(3);
        $girl = $this->girl();

        $this->missed($a, $girl);
        $this->declined($b, $girl);
        $this->assertSame(1, $girl->fresh()->missed_call_streak);
        $this->missed($b, $girl);
        $this->declined($c, $girl);
        $this->assertSame('online', $girl->fresh()->presence_status);
        $this->assertSame(2, $girl->fresh()->missed_call_streak);
        $this->missed($c, $girl);
        $this->assertSame('offline', $girl->fresh()->presence_status);
    }

    public function test_ending_a_ringing_call_as_the_callee_is_a_neutral_decline_even_at_threshold_one(): void
    {
        config(['agora.host_auto_offline_after_missed' => 1]);
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl, $this->key())['call']['id'];
        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/end")->assertOk();

        $this->assertSame(CallSession::STATUS_REJECTED, CallSession::query()->findOrFail($id)->status);
        $this->assertSame('online', $girl->fresh()->presence_status);
        $this->assertSame(0, $girl->fresh()->missed_call_streak);
    }

    public function test_threshold_one_switches_her_offline_on_the_first_ring_out_and_is_singular(): void
    {
        config(['agora.host_auto_offline_after_missed' => 1]);
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $this->missed($boy, $girl);

        $this->assertSame('offline', $girl->fresh()->presence_status);
        $notice = UserNotification::query()->where('user_id', $girl->id)->where('type', MissedCallPresenceGuard::NOTIFICATION_TYPE)->sole();
        $this->assertStringContainsString('You missed 1 call in a row', (string) $notice->message);
    }

    public function test_answering_a_call_resets_the_run(): void
    {
        [$a, $b] = $this->boys(2);
        $girl = $this->girl();

        $this->missed($a, $girl);
        $this->missed($b, $girl);
        $this->assertSame(2, $girl->fresh()->missed_call_streak);
        $call = $this->answeredCall($a, $girl, 'video', $this->key());
        $girl = $girl->fresh();
        $this->assertSame(0, $girl->missed_call_streak);
        $this->assertNull($girl->missed_call_streak_callers);
        $this->actingAs($a)->postJson("/api/v1/calls/{$call->id}/end", ['reason' => 'hangup'])->assertOk();

        // A ring-out after the answer is a fresh first entry of the new run.
        $this->missed($a, $girl);
        $this->assertSame(1, $girl->fresh()->missed_call_streak);
        $this->assertSame([$a->id], $girl->fresh()->missed_call_streak_callers);
    }

    public function test_threshold_zero_turns_the_rule_off(): void
    {
        config(['agora.host_auto_offline_after_missed' => 0]);
        $girl = $this->girl();
        foreach ($this->boys(4) as $boy) {
            $this->missed($boy, $girl);
        }
        $this->assertSame('online', $girl->fresh()->presence_status);
        $this->assertSame(0, $girl->fresh()->missed_call_streak);
    }

    public function test_the_threshold_is_configurable_and_named_in_the_notice(): void
    {
        config(['agora.host_auto_offline_after_missed' => 2]);
        [$a, $b] = $this->boys(2);
        $girl = $this->girl();
        $this->missed($a, $girl);
        $this->missed($b, $girl);

        $this->assertSame('offline', $girl->fresh()->presence_status);
        $notice = UserNotification::query()->where('user_id', $girl->id)->where('type', MissedCallPresenceGuard::NOTIFICATION_TYPE)->sole();
        $this->assertStringContainsString('You missed 2 calls in a row', (string) $notice->message);
    }

    public function test_other_ringing_calls_end_and_the_presence_broadcast_is_queued_on_auto_offline(): void
    {
        Queue::fake([BroadcastMemberPresence::class]);
        $girl = $this->girl();
        [$a, $b, $c, $other] = $this->boys(4);
        $this->missed($a, $girl);
        $this->missed($b, $girl);
        // The third caller's ring is the one that runs out.
        $id = $this->startVideoCall($c, $girl, $this->key())['call']['id'];
        // A second ring that is still waiting (a girl is normally busy while one rings, so the row is made directly).
        $ringing = CallSession::query()->forceCreate([
            'caller_id' => $other->id, 'callee_id' => $girl->id, 'type' => 'video', 'mode' => 'direct',
            'status' => CallSession::STATUS_RINGING, 'ring_expires_at' => now()->addSeconds(100),
            'idempotency_key' => $this->key(), 'channel_name' => 'ch-second-'.$this->keys,
        ])->id;
        $this->travel(46)->seconds();
        $this->actingAs($c)->getJson("/api/v1/calls/{$id}")->assertOk()->assertJsonPath('data.call.status', 'missed');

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
        $this->assertSame([$boy->id], $girl->fresh()->missed_call_streak_callers);
    }

    public function test_calls_the_caller_cancelled_neither_count_nor_break_the_run(): void
    {
        [$a, $b, $c] = $this->boys(3);
        $girl = $this->girl();

        $this->missed($a, $girl);
        $id = $this->startVideoCall($b, $girl, $this->key())['call']['id'];
        $this->actingAs($b)->postJson("/api/v1/calls/{$id}/cancel")->assertOk();
        $this->assertSame(1, $girl->fresh()->missed_call_streak);
        $this->missed($b, $girl);
        $this->assertSame(2, $girl->fresh()->missed_call_streak);
        $this->assertSame('online', $girl->fresh()->presence_status);

        $this->missed($c, $girl);
        $this->assertSame('offline', $girl->fresh()->presence_status);
    }

    public function test_going_online_herself_resets_the_run(): void
    {
        [$a, $b, $c] = $this->boys(3);
        $girl = $this->girl();
        $this->missed($a, $girl);
        $this->missed($b, $girl);
        $this->assertSame(2, $girl->fresh()->missed_call_streak);

        $this->actingAs($girl->fresh())->patchJson('/api/v1/home/presence', ['online' => true])->assertOk()->assertJsonPath('online', true);
        $this->assertSame(0, $girl->fresh()->missed_call_streak);
        $this->assertNull($girl->fresh()->missed_call_streak_callers);

        $this->missed($a, $girl);
        $this->missed($b, $girl);
        $this->assertSame('online', $girl->fresh()->presence_status);
        $this->missed($c, $girl);
        $this->assertSame('offline', $girl->fresh()->presence_status);
    }

    public function test_after_an_auto_offline_and_going_online_again_it_takes_three_new_ring_outs(): void
    {
        [$a, $b, $c] = $this->boys(3);
        $girl = $this->girl();
        $this->missed($a, $girl);
        $this->missed($b, $girl);
        $this->missed($c, $girl);
        $this->assertSame('offline', $girl->fresh()->presence_status);

        $this->actingAs($girl->fresh())->patchJson('/api/v1/home/presence', ['online' => true])->assertOk();
        $this->missed($a, $girl);
        $this->missed($b, $girl);
        $this->assertSame('online', $girl->fresh()->presence_status);
        $this->missed($c, $girl);
        $this->assertSame('offline', $girl->fresh()->presence_status);
        $this->assertSame(2, UserNotification::query()->where('user_id', $girl->id)->where('type', MissedCallPresenceGuard::NOTIFICATION_TYPE)->count());
    }

    public function test_a_girl_who_is_already_offline_is_left_alone(): void
    {
        [$a, $b, $c] = $this->boys(3);
        $girl = $this->girl();
        $this->missed($a, $girl);
        $this->missed($b, $girl);
        $id = $this->startVideoCall($c, $girl, $this->key())['call']['id'];
        // She switches offline herself while the third call is ringing: the ring is closed at once (not a miss), so the guard never runs.
        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => false])->assertOk();
        $this->travel(46)->seconds();
        app(CallService::class)->sweep();

        $this->assertSame(CallSession::STATUS_FAILED, CallSession::query()->findOrFail($id)->status);
        $this->assertSame('offline', $girl->fresh()->presence_status);
        $this->assertSame(0, UserNotification::query()->where('user_id', $girl->id)->where('type', MissedCallPresenceGuard::NOTIFICATION_TYPE)->count());
    }

    /** @return list<User> */
    private function boys(int $count): array
    {
        return array_map(fn (): User => $this->boy(1000), range(1, $count));
    }

    private function device(User $user): PushDevice
    {
        $token = $user->createToken('app')->accessToken;

        return PushDevice::query()->create([
            'user_id' => $user->id, 'personal_access_token_id' => $token->id, 'fid' => 'fid_'.str_repeat('A', 22).$user->id, 'platform' => 'android', 'last_seen_at' => now(),
        ]);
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
