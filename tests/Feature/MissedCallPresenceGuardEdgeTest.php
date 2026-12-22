<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\BroadcastMemberPresence;
use App\Models\CallSession;
use App\Models\NotificationAutomaticSetting;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Calls\CallService;
use App\Services\Calls\MissedCallPresenceGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** Guard edge cases: random-mode calls, non-girl callees, failed calls, idempotency, unrelated girls. */
final class MissedCallPresenceGuardEdgeTest extends TestCase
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
        return 'edge-key-'.str_pad((string) ++$this->keys, 6, '0', STR_PAD_LEFT);
    }

    private function notices(User $girl): int
    {
        return UserNotification::query()->where('user_id', $girl->id)->where('type', MissedCallPresenceGuard::NOTIFICATION_TYPE)->count();
    }

    /** Rings out one call (direct, or random when $random) and applies the timeout the way the caller's poll does. */
    private function ringOut(User $boy, User $girl, bool $random = false): CallSession
    {
        $payload = $random
            ? ['type' => 'video', 'random' => true, 'profile_key' => $this->profileKey($girl), 'idempotency_key' => $this->key()]
            : ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => $this->key()];
        $id = $this->actingAs($boy)->postJson('/api/v1/calls', $payload)->assertCreated()->json('data.call.id');
        $this->travel(46)->seconds();
        $this->actingAs($boy)->getJson("/api/v1/calls/{$id}")->assertOk()->assertJsonPath('data.call.status', 'missed');

        return CallSession::query()->findOrFail($id);
    }

    /** @return list<User> */
    private function boys(int $count): array
    {
        return array_map(fn (): User => $this->boy(1000), range(1, $count));
    }

    public function test_a_mix_of_random_and_direct_missed_calls_counts_as_one_run(): void
    {
        [$a, $b, $c] = $this->boys(3);
        $girl = $this->girl();

        $this->assertSame('random', $this->ringOut($a, $girl, random: true)->mode);
        $this->ringOut($b, $girl);
        $this->assertSame('online', $girl->fresh()->presence_status);
        $this->ringOut($c, $girl, random: true);

        $this->assertSame('offline', $girl->fresh()->presence_status);
        $this->assertSame(1, $this->notices($girl));
    }

    public function test_misses_of_another_girl_do_not_count(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $other = $this->girl();

        $this->ringOut($boy, $girl);
        $this->ringOut($boy, $other);
        $this->ringOut($boy, $other);
        $this->assertSame('online', $girl->fresh()->presence_status);
        $this->assertSame('online', $other->fresh()->presence_status);
    }

    public function test_a_boy_callee_is_never_switched_offline(): void
    {
        $boy = $this->boy(1000);
        $other = $this->person('boy', ['presence_status' => 'online']);
        foreach ([1, 2, 3] as $i) {
            $call = CallSession::query()->forceCreate([
                'caller_id' => $boy->id, 'callee_id' => $other->id, 'type' => 'video', 'mode' => 'direct',
                'status' => CallSession::STATUS_MISSED, 'end_reason' => 'timeout', 'ended_at' => now(),
                'idempotency_key' => $this->key(), 'channel_name' => 'ch-'.$i.'-'.$this->keys,
            ]);
            $this->assertFalse(DB::transaction(fn (): bool => app(MissedCallPresenceGuard::class)->recordRingOut($call)));
        }
        $this->assertSame('online', $other->fresh()->presence_status);
        $this->assertSame(0, $this->notices($other));
    }

    public function test_failed_calls_are_skipped_like_cancelled_ones(): void
    {
        [$boy, $b, $c] = $this->boys(3);
        $girl = $this->girl();
        $this->ringOut($boy, $girl);
        $this->ringOut($b, $girl);
        CallSession::query()->forceCreate([
            'caller_id' => $boy->id, 'callee_id' => $girl->id, 'type' => 'video', 'mode' => 'direct',
            'status' => CallSession::STATUS_FAILED, 'end_reason' => 'insufficient_balance', 'ended_at' => now(),
            'idempotency_key' => $this->key(), 'channel_name' => 'ch-failed-'.$this->keys,
        ]);
        $this->assertSame('online', $girl->fresh()->presence_status);
        $this->ringOut($c, $girl);
        $this->assertSame('offline', $girl->fresh()->presence_status);
    }

    public function test_running_the_guard_again_for_the_same_call_does_not_notify_twice(): void
    {
        [$a, $b, $c] = $this->boys(3);
        $girl = $this->girl();
        $this->ringOut($a, $girl);
        $this->ringOut($b, $girl);
        $third = $this->ringOut($c, $girl);
        $this->assertSame('offline', $girl->fresh()->presence_status);

        // She is offline now, so a repeat count is a no-op.
        $this->assertFalse(DB::transaction(fn (): bool => app(MissedCallPresenceGuard::class)->recordRingOut($third)));
        $this->assertSame(1, $this->notices($girl));

        // Even if she was switched back online, the dedupe key keeps the notification single for this call.
        $girl->forceFill(['presence_status' => 'online'])->save();
        app(MissedCallPresenceGuard::class)->afterAutoOffline($third);
        $this->assertSame(1, $this->notices($girl));
    }

    /** A ringing call whose ring already ran out, as several simultaneous callers would leave it for the sweeper. */
    private function expiredRing(User $boy, User $girl): CallSession
    {
        return CallSession::query()->forceCreate([
            'caller_id' => $boy->id, 'callee_id' => $girl->id, 'type' => 'video', 'mode' => 'direct',
            'status' => CallSession::STATUS_RINGING, 'ring_expires_at' => now()->subSecond(),
            'idempotency_key' => $this->key(), 'channel_name' => 'ch-expired-'.$this->keys,
        ]);
    }

    public function test_three_calls_timing_out_in_the_same_sweep_give_one_offline_switch_one_notice_and_one_presence_broadcast(): void
    {
        Queue::fake([BroadcastMemberPresence::class]);
        $girl = $this->girl();
        foreach ([$this->boy(1000), $this->boy(1000), $this->boy(1000)] as $boy) {
            $this->expiredRing($boy, $girl);
        }
        $totals = app(CallService::class)->sweep();

        $this->assertSame(3, $totals['missed']);
        $this->assertSame('offline', $girl->fresh()->presence_status);
        $this->assertSame(1, $this->notices($girl), 'Streak 3 triggers exactly once even though three checks ran back to back.');
        Queue::assertPushed(BroadcastMemberPresence::class, 1);

        // A repeated sweep and a repeated guard run for the last call change nothing.
        app(CallService::class)->sweep();
        $last = CallSession::query()->where('callee_id', $girl->id)->orderByDesc('id')->firstOrFail();
        $this->assertFalse(DB::transaction(fn (): bool => app(MissedCallPresenceGuard::class)->recordRingOut($last)));
        $this->assertSame(1, $this->notices($girl));
        Queue::assertPushed(BroadcastMemberPresence::class, 1);
    }

    public function test_two_misses_swept_together_do_not_switch_her_offline_and_the_third_does_once(): void
    {
        $girl = $this->girl();
        [$a, $b, $c] = $this->boys(3);
        foreach ([$a, $b] as $boy) {
            $this->expiredRing($boy, $girl);
        }
        app(CallService::class)->sweep();
        $this->assertSame('online', $girl->fresh()->presence_status);
        $this->assertSame(0, $this->notices($girl));

        $this->expiredRing($c, $girl);
        app(CallService::class)->sweep();
        $this->assertSame('offline', $girl->fresh()->presence_status);
        $this->assertSame(1, $this->notices($girl));
    }

    public function test_an_offline_girl_gets_no_incoming_call_until_she_switches_back_online_herself(): void
    {
        [$boy, $b, $c] = $this->boys(3);
        $girl = $this->girl();
        foreach ([$boy, $b, $c] as $caller) {
            $this->ringOut($caller, $girl);
        }
        $this->assertSame('offline', $girl->fresh()->presence_status);

        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => $this->key()])->assertStatus(409);
        $this->assertSame(3, CallSession::query()->where('callee_id', $girl->id)->count(), 'No call row was created for the offline girl.');

        // Time passing never switches her back on.
        $this->travel(2)->days();
        $this->assertSame('offline', $girl->fresh()->presence_status);

        // She switches herself back on (the request also records her activity, which a bare database flip would not).
        $this->actingAs($girl->fresh())->patchJson('/api/v1/home/presence', ['online' => true])->assertOk();
        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => $this->key()])->assertCreated();
    }
}
