<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPresenceChanged;
use App\Models\AdminUser;
use App\Models\CallSession;
use App\Services\Admin\UserPresenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** A host in an ongoing call cannot change her presence herself; ringing, boys, admins and the end of the call are unaffected. */
final class PresenceCallLockTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private const PATHS = ['/api/v1/home/presence', '/api/mobile/v1/home/presence'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
    }

    private function lockedJson(string $message = "You're on a call. You can change your status after the call ends."): array
    {
        return ['message' => $message, 'code' => 'presence_locked_in_call'];
    }

    public function test_offline_is_refused_during_an_ongoing_call_and_nothing_changes(): void
    {
        $girl = $this->girl(true);
        $call = $this->answeredCall($this->boy(500), $girl);
        $seen = $girl->fresh()->last_seen_at;
        Event::fake([MemberPresenceChanged::class]);
        $this->travel(5)->seconds();

        foreach (self::PATHS as $path) {
            $this->actingAs($girl)->patchJson($path, ['online' => false])
                ->assertStatus(409)->assertJson($this->lockedJson() + ['online' => true]);
        }

        $girl->refresh();
        $this->assertSame('online', $girl->presence_status);
        $this->assertEquals($seen, $girl->last_seen_at);
        $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status);
        Event::assertNotDispatched(MemberPresenceChanged::class);
    }

    public function test_online_is_refused_during_an_ongoing_call_and_reports_the_current_status(): void
    {
        $girl = $this->girl(true);
        $this->answeredCall($this->boy(500), $girl);
        // Admin put her offline while the call runs: the lock reports offline and a switch-on is refused too.
        $girl->forceFill(['presence_status' => 'offline'])->save();

        foreach (self::PATHS as $path) {
            $this->actingAs($girl)->patchJson($path, ['online' => true])
                ->assertStatus(409)->assertJson($this->lockedJson() + ['online' => false]);
        }
        $this->assertSame('offline', $girl->fresh()->presence_status);
    }

    public function test_the_status_can_be_changed_again_after_the_call_ends(): void
    {
        $girl = $this->girl(true);
        $call = $this->answeredCall($boy = $this->boy(500), $girl);
        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => false])->assertStatus(409);

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();

        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => false])->assertOk()->assertJson(['online' => false]);
        $this->assertSame('offline', $girl->fresh()->presence_status);
    }

    public function test_a_ringing_call_does_not_lock_and_going_offline_still_ends_the_ring(): void
    {
        $girl = $this->girl(true);
        $callId = $this->startVideoCall($this->boy(500), $girl)['call']['id'];

        $this->actingAs($girl)->patchJson('/api/mobile/v1/home/presence', ['online' => false])->assertOk();

        $this->assertSame(CallSession::STATUS_FAILED, CallSession::query()->findOrFail($callId)->status);
        $this->assertSame('offline', $girl->fresh()->presence_status);
    }

    public function test_a_stale_ongoing_call_is_settled_and_does_not_lock(): void
    {
        $girl = $this->girl(true);
        $call = $this->answeredCall($this->boy(500), $girl);
        $this->travel(5)->minutes();

        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => false])->assertOk();

        $this->assertNotSame(CallSession::STATUS_ONGOING, $call->fresh()->status);
        $this->assertSame('offline', $girl->fresh()->presence_status);
    }

    public function test_a_boy_is_never_locked(): void
    {
        $girl = $this->girl(true);
        $boy = $this->boy(500);
        $this->answeredCall($boy, $girl);

        $this->actingAs($boy)->patchJson('/api/v1/home/presence', ['online' => false])->assertOk();
    }

    public function test_the_admin_can_still_change_her_status_during_a_call(): void
    {
        $girl = $this->girl(true);
        $call = $this->answeredCall($this->boy(500), $girl);
        $admin = AdminUser::query()->create(['name' => 'Ops', 'email' => 'ops@example.test', 'password' => bcrypt('secret-secret-1')]);

        app(UserPresenceService::class)->update(request(), $admin, $girl, 'offline', 'Support request from host');

        $this->assertSame('offline', $girl->fresh()->presence_status);
        $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status);
    }
}
