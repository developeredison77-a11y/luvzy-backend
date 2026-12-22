<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Events\MemberPresencePatched;
use App\Models\CallSession;
use App\Models\User;
use App\Models\UserInteraction;
use App\Services\Calls\MissedCallPresenceGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** The auto-offline after three missed calls also patches the boys who can see her, per recipient. */
final class MissedCallPresencePatchTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->bootCallFixtures();
        config(['broadcasting.default' => 'reverb']);
    }

    public function test_auto_offline_patches_eligible_boys_and_skips_a_blocked_one(): void
    {
        $caller = $this->boy(1000);
        $viewer = $this->boy();
        $blocker = $this->boy();
        foreach ([$caller, $viewer, $blocker] as $boy) {
            $boy->forceFill(['last_seen_at' => now()])->save();
        }
        $blockedByHer = $this->boy();
        $blockedByHer->forceFill(['last_seen_at' => now()])->save();
        $girl = $this->girl();
        UserInteraction::query()->create(['user_id' => $blocker->id, 'target_user_id' => $girl->id, 'type' => 'block']);
        UserInteraction::query()->create(['user_id' => $girl->id, 'target_user_id' => $blockedByHer->id, 'type' => 'block']);

        $girl->forceFill(['missed_call_streak' => 2, 'missed_call_streak_callers' => [$viewer->id, $blocker->id]])->save();
        $id = $this->startVideoCall($caller, $girl, 'presence-patch-0')['call']['id'];
        CallSession::query()->whereKey($id)->update(['status' => CallSession::STATUS_MISSED, 'end_reason' => 'timeout', 'ended_at' => now()]);
        Event::fake([MemberPageUpdated::class, MemberPresencePatched::class]);

        $call = CallSession::query()->findOrFail($id);
        $this->assertTrue(DB::transaction(fn (): bool => app(MissedCallPresenceGuard::class)->recordRingOut($call)));
        app(MissedCallPresenceGuard::class)->afterAutoOffline($call);

        $this->assertSame('offline', $girl->fresh()->presence_status);
        $ids = Event::dispatched(MemberPresencePatched::class)->flatMap(fn (array $args): array => $args[0]->recipientIds)->all();
        $this->assertEqualsCanonicalizing([$caller->id, $viewer->id], $ids);
        $this->assertSame([['id' => $girl->id, 'online' => false]], Event::dispatched(MemberPresencePatched::class)->first()[0]->members);
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === 0 && $event->audienceRole === 'boy' && $event->resources === ['home', 'presence', 'profiles', 'profile', 'explore', 'favorites', 'likes', 'chat', 'calls', 'stories', 'spotlight']);
        $this->assertInstanceOf(User::class, $girl);
    }
}
