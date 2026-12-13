<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Story;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/** Explore cards show my own heart / Interest state, like the Home "Active" cards. */
final class ExploreInteractionStateTest extends TestCase
{
    use RefreshDatabase;

    public function test_explore_reports_my_like_and_interest_per_profile(): void
    {
        $viewer = $this->member('boy');
        $liked = $this->member('girl', 'Liked Girl');
        $interested = $this->member('girl', 'Interested Girl');
        $other = $this->member('girl', 'Other Girl');
        $this->member('boy', 'Someone Else');
        Auth::forgetGuards();
        $this->actingAs($viewer, 'web');

        $this->putJson("/api/v1/home/interactions/{$liked->id}", ['type' => 'like', 'active' => true])->assertOk();
        $this->putJson("/api/v1/home/interactions/{$interested->id}", ['type' => 'interest', 'active' => true])->assertOk();

        $rows = collect($this->getJson('/api/v1/home/explore?per_page=20')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame([true, false], [$rows[$liked->id]['liked'], $rows[$liked->id]['interest_sent']]);
        $this->assertSame([false, true], [$rows[$interested->id]['liked'], $rows[$interested->id]['interest_sent']]);
        $this->assertSame([false, false], [$rows[$other->id]['liked'], $rows[$other->id]['interest_sent']]);
    }

    public function test_a_heart_and_a_profile_interest_are_the_same_interested_state_everywhere(): void
    {
        $viewer = $this->member('boy');
        $girl = $this->member('girl', 'Nila');
        $girl->forceFill(['presence_status' => 'online', 'last_seen_at' => now()])->save();
        Auth::forgetGuards();
        $this->actingAs($viewer, 'web');

        // "Send interest" on the profile page...
        $this->putJson("/api/v1/home/interactions/{$girl->id}", ['type' => 'interest', 'active' => true])->assertOk();
        // ...shows as a filled heart on Home and puts her in Matches.
        $this->getJson('/api/v1/home/active-profiles')->assertOk()->assertJsonPath('data.0.liked', true);
        $this->getJson('/api/v1/home/favorites')->assertOk()->assertJsonPath('data.0.name', 'Nila');
        $this->getJson('/api/v1/home/explore?favorites_only=1')->assertOk()->assertJsonPath('meta.total', 1);

        // Turning the Home heart off withdraws the interest too.
        $key = $this->getJson('/api/v1/home/active-profiles')->json('data.0.profile_key');
        $this->putJson("/api/v1/home/active-profiles/{$key}/like", ['active' => false])->assertOk();
        $this->getJson("/api/v1/home/profiles/{$girl->id}")->assertOk()->assertJsonPath('liked', false)->assertJsonPath('interest_sent', false);
        $this->getJson('/api/v1/home/favorites')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_story_shows_interested_for_a_liked_owner(): void
    {
        $viewer = $this->member('boy');
        $girl = $this->member('girl', 'Nila');
        Story::query()->create(['user_id' => $girl->id, 'media_type' => 'image', 'media_path' => 'website/stories/x.jpg', 'status' => 'approved', 'approved_at' => now()->subHour(), 'published_at' => now()->subHour(), 'expires_at' => now()->addDay()]);
        Auth::forgetGuards();
        $this->actingAs($viewer, 'web');

        $this->getJson('/api/v1/home/stories')->assertOk()->assertJsonPath('data.0.interest_sent', false);
        $this->putJson("/api/v1/home/interactions/{$girl->id}", ['type' => 'like', 'active' => true])->assertOk();
        $this->getJson('/api/v1/home/stories')->assertOk()->assertJsonPath('data.0.interest_sent', true);
    }

    private function member(string $type, string $name = 'Member'): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['name' => $name, 'status' => 'active', 'is_verified' => true]);
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }
}
