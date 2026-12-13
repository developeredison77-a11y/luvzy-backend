<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Models\CallSession;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Calls\CallService;
use App\Services\Calls\MissedCallPresenceGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Event;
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
        $notice = UserNotification::query()->where('user_id', $girl->id)->where('type', MissedCallPresenceGuard::NOTIFICATION_TYPE)->sole();
        $this->assertSame('You are offline now', $notice->title);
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

    public function test_answering_or_declining_a_call_breaks_the_run(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();

        $this->missed($boy, $girl);
        $this->missed($boy, $girl);
        $call = $this->answeredCall($boy, $girl, 'video', $this->key());
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end", ['reason' => 'hangup'])->assertOk();
        $this->missed($boy, $girl);
        $this->missed($boy, $girl);
        $this->assertSame('online', $girl->fresh()->presence_status);

        $id = $this->startVideoCall($boy, $girl, $this->key())['call']['id'];
        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/reject")->assertOk();
        $this->missed($boy, $girl);
        $this->missed($boy, $girl);
        $this->assertSame('online', $girl->fresh()->presence_status);

        $this->missed($boy, $girl);
        $this->assertSame('offline', $girl->fresh()->presence_status);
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

    public function test_after_she_goes_online_again_it_takes_three_new_misses(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $this->missed($boy, $girl);
        $this->missed($boy, $girl);
        $this->missed($boy, $girl);
        $this->assertSame('offline', $girl->fresh()->presence_status);

        // A fresh instance, as a real request would load: the test's copy still says "online", which would make the save a no-op.
        $this->actingAs($girl->fresh())->patchJson('/api/v1/home/presence', ['online' => true])->assertOk()->assertJsonPath('online', true);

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

    public function test_a_later_answered_call_wins_over_an_older_miss_checked_late(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $this->missed($boy, $girl);
        $this->missed($boy, $girl);
        $third = $this->missed($boy, $girl, check: false);
        $girl->forceFill(['presence_status' => 'online'])->save();
        $this->answeredCall($boy, $girl, 'video', $this->key());

        $this->assertFalse(app(MissedCallPresenceGuard::class)->afterMissed($third));
        $this->assertSame('online', $girl->fresh()->presence_status);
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
