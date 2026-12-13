<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\HostCallPlan;
use App\Models\User;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The website's /online page (Explore with online_only) and Home's Active carousel limit. */
final class OnlineMembersListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(HostCallPlanSeeder::class);
    }

    public function test_boys_see_only_girls_who_are_online_and_explore_still_lists_everyone(): void
    {
        $boy = $this->member('boy', 'Arjun');
        $this->member('girl', 'Online Meera');
        $this->member('girl', 'Online Tara');
        $this->member('girl', 'Offline Diya', 'offline');
        Sanctum::actingAs($boy);

        $online = $this->getJson('/api/v1/home/explore?online_only=1&per_page=24')->assertOk()->assertJsonPath('meta.total', 2);
        $this->assertEqualsCanonicalizing(['Online Meera', 'Online Tara'], collect($online->json('data'))->pluck('name')->all());
        $this->getJson('/api/v1/home/explore?per_page=24')->assertOk()->assertJsonPath('meta.total', 3);
        // Other filters still apply on the online list.
        $this->getJson('/api/v1/home/explore?online_only=1&q=Tara')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.name', 'Online Tara');
    }

    public function test_for_girls_every_boy_counts_as_online(): void
    {
        $girl = $this->member('girl', 'Meera');
        $this->member('boy', 'Arjun');
        $this->member('boy', 'Rahul', 'offline');
        Sanctum::actingAs($girl);

        $this->getJson('/api/v1/home/explore?online_only=1')->assertOk()->assertJsonPath('meta.total', 2);
    }

    public function test_home_carousel_takes_a_few_profiles_but_counts_everyone_online(): void
    {
        $boy = $this->member('boy', 'Arjun');
        foreach (range(1, 5) as $i) {
            $this->member('girl', 'Girl '.$i);
        }
        Sanctum::actingAs($boy);

        $limited = $this->getJson('/api/v1/home/active-profiles?limit=3')->assertOk()->assertJsonPath('online_count', 5);
        $this->assertCount(3, $limited->json('data'));
        // Without a limit (the mobile app) everyone is returned as before.
        $this->assertCount(5, $this->getJson('/api/v1/home/active-profiles')->assertOk()->json('data'));
        $this->getJson('/api/v1/home/active-profiles?limit=0')->assertUnprocessable();
    }

    public function test_home_excludes_profiles_that_cannot_be_opened_without_a_city(): void
    {
        $boy = $this->member('boy', 'Arjun');
        $complete = $this->member('girl', 'Complete Meera');
        $incomplete = $this->member('girl', 'Incomplete Tara');
        $incomplete->profile->forceFill(['city' => null])->save();
        Sanctum::actingAs($boy);

        $active = $this->getJson('/api/v1/home/active-profiles')->assertOk();
        $active->assertJsonPath('online_count', 1);
        $this->assertSame([$complete->name], collect($active->json('data'))->pluck('name')->all());
        $this->getJson('/api/v1/home/profiles/'.$complete->id)->assertOk();
        $this->getJson('/api/v1/home/profiles/'.$incomplete->id)->assertNotFound();
    }

    private function member(string $type, string $name, string $presence = 'online'): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['name' => $name]);
        $plan = $type === 'girl' ? ['host_call_plan_id' => HostCallPlan::query()->where('slug', 'friendly')->value('id')] : [];
        $user->forceFill(['status' => 'active', 'is_verified' => true, 'presence_status' => $presence, 'last_seen_at' => now(), 'chat_enabled' => true, 'profile_image_path' => 'users/'.$name.'.webp', ...$plan])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(24)->toDateString(), 'city' => 'Kochi']);

        return $user->refresh();
    }
}
