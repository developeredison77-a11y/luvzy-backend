<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** Call actions tell the other participant only when they changed the call, so replays cannot flood her with hints. */
final class CallBroadcastScopeTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->bootCallFixtures();
    }

    public function test_a_real_change_is_announced_to_both_but_replays_and_hiding_only_to_the_actor(): void
    {
        $boy = $this->boy(200);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];

        Event::fake([MemberPageUpdated::class]);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$id}/cancel")->assertOk();
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $girl->id);

        Event::fake([MemberPageUpdated::class]);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$id}/cancel")->assertOk();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$id}/end", ['reason' => 'hangup'])->assertOk();
        $this->actingAs($boy)->deleteJson("/api/v1/calls/{$id}")->assertOk();
        $this->actingAs($boy)->deleteJson("/api/v1/calls/{$id}")->assertOk();
        Event::assertNotDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $girl->id);
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $boy->id);
    }

    public function test_a_new_call_rings_her_open_apps_however_it_was_addressed(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();

        Event::fake([MemberPageUpdated::class]);
        $id = $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'audio', 'random' => true, 'idempotency_key' => 'call-key-random-1'])
            ->assertCreated()->json('data.call.id');
        $this->assertNotNull($id);
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $girl->id && in_array('calls', $event->resources, true));

        $this->actingAs($boy)->postJson("/api/v1/calls/{$id}/cancel")->assertOk();
        Event::fake([MemberPageUpdated::class]);
        $this->startVideoCall($boy, $girl, 'call-key-direct-1');
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $girl->id && in_array('calls', $event->resources, true));
    }
}
