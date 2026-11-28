<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

final class RealtimeBroadcastingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['broadcasting.default' => 'reverb']);
        require base_path('routes/channels.php');
    }

    public function test_member_private_channel_requires_the_matching_authenticated_member(): void
    {
        $boy = $this->member('boy');
        $girl = $this->member('girl');

        $this->actingAs($boy)->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-App.Models.User.'.$boy->id,
        ])->assertOk();

        $this->actingAs($girl)->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-App.Models.User.'.$boy->id,
        ])->assertForbidden();
    }

    public function test_shared_member_channel_only_allows_members_of_its_account_type(): void
    {
        $boy = $this->member('boy');
        $girl = $this->member('girl');

        $this->actingAs($boy)->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-App.Members.boy',
        ])->assertOk();

        $this->actingAs($boy)->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-App.Members.girl',
        ])->assertForbidden();

        $this->actingAs($girl)->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-App.Members.girl',
        ])->assertOk();
    }

    public function test_member_presence_changes_broadcast_to_the_opposite_type_and_self(): void
    {
        $girl = $this->member('girl');
        Event::fake([MemberPageUpdated::class]);

        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => false])->assertOk()->assertJsonPath('online', false);
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === 0 && $event->audienceRole === 'boy' && in_array('presence', $event->resources, true)
        );
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $girl->id && in_array('home', $event->resources, true)
        );

        $this->patchJson('/api/v1/home/presence', ['online' => true])->assertOk()->assertJsonPath('online', true);
        Event::assertDispatchedTimes(MemberPageUpdated::class, 4);
    }

    private function member(string $type): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create();
        $user->forceFill(['status' => 'active', 'is_verified' => true])->save();
        $user->profile()->create([
            'account_type' => $type,
            'date_of_birth' => now()->subYears(25)->toDateString(),
            'city' => 'Test City',
        ]);

        return $user;
    }
}
