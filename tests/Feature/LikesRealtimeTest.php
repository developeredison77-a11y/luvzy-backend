<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Models\HostCallPlan;
use App\Models\User;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** A like / interest toward a member refreshes that member's Liked you page at once. */
final class LikesRealtimeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(HostCallPlanSeeder::class);
    }

    public function test_liking_and_unliking_refreshes_the_other_members_liked_you_page(): void
    {
        $boy = $this->member('boy', 'Arjun');
        $girl = $this->member('girl', 'Meera');
        Event::fake([MemberPageUpdated::class]);
        Sanctum::actingAs($boy);

        $this->putJson("/api/v1/home/interactions/{$girl->id}", ['type' => 'interest', 'active' => true])->assertOk();
        $this->assertTargetRefreshed($girl, 1);
        $this->putJson("/api/v1/home/interactions/{$girl->id}", ['type' => 'interest', 'active' => false])->assertOk();
        $this->assertTargetRefreshed($girl, 2);

        // From Home's Active carousel (profile key) too.
        $key = collect($this->getJson('/api/v1/home/active-profiles')->assertOk()->json('data'))->firstWhere('name', 'Meera')['profile_key'];
        $this->putJson("/api/v1/home/active-profiles/{$key}/like", ['active' => true])->assertOk();
        $this->assertTargetRefreshed($girl, 3);
        $this->putJson("/api/v1/home/active-profiles/{$key}/interest", ['active' => true])->assertOk();
        $this->assertTargetRefreshed($girl, 4);
    }

    public function test_the_page_refreshes_even_when_the_member_turned_notifications_off(): void
    {
        $boy = $this->member('boy', 'Arjun');
        $girl = $this->member('girl', 'Meera');
        $boy->profile()->update(['notifications_enabled' => false]);
        Event::fake([MemberPageUpdated::class]);
        Sanctum::actingAs($girl);

        $this->putJson("/api/v1/home/interactions/{$boy->id}", ['type' => 'like', 'active' => true])->assertOk();

        $this->assertTargetRefreshed($boy, 1);
        $this->assertDatabaseMissing('user_notifications', ['user_id' => $boy->id]);
        Sanctum::actingAs($boy);
        $this->getJson('/api/v1/home/likes-received')->assertOk()->assertJsonPath('data.0.name', 'Meera');
    }

    private function assertTargetRefreshed(User $target, int $times): void
    {
        $dispatched = Event::dispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $target->id
            && in_array('likes', $event->resources, true) && ! in_array('notifications', $event->resources, true));
        $this->assertCount($times, $dispatched);
    }

    private function member(string $type, string $name): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['name' => $name]);
        $plan = $type === 'girl' ? ['host_call_plan_id' => HostCallPlan::query()->where('slug', 'friendly')->value('id')] : [];
        $user->forceFill(['status' => 'active', 'is_verified' => true, 'presence_status' => 'online', 'last_seen_at' => now(), 'chat_enabled' => true, 'profile_image_path' => 'users/'.$name.'.webp', ...$plan])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(24)->toDateString(), 'city' => 'Kochi']);

        return $user->refresh();
    }
}
