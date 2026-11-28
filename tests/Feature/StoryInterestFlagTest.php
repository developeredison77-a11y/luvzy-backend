<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Story;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Stories tell the viewer whether they already sent interest to the story's owner (the story viewer's Interest button). */
final class StoryInterestFlagTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_the_story_feed_and_story_show_reflect_interest_sent_to_the_owner(): void
    {
        $owner = $this->member('girl');
        $story = $this->storyRow($owner);
        $viewer = $this->member('boy');

        $this->asMember($viewer)->getJson('/api/v1/home/stories')->assertOk()->assertJsonPath('data.0.interest_sent', false);

        $this->putJson("/api/v1/home/interactions/{$owner->id}", ['type' => 'interest', 'active' => true])->assertOk()->assertJsonPath('active', true);
        $this->getJson('/api/v1/home/stories')->assertOk()->assertJsonPath('data.0.interest_sent', true);
        $this->getJson("/api/v1/home/stories/{$story->id}")->assertOk()->assertJsonPath('data.interest_sent', true);

        $this->putJson("/api/v1/home/interactions/{$owner->id}", ['type' => 'interest', 'active' => false])->assertOk();
        $this->getJson('/api/v1/home/stories')->assertOk()->assertJsonPath('data.0.interest_sent', false);
    }

    public function test_interest_from_someone_else_and_my_own_stories_never_count(): void
    {
        $owner = $this->member('girl');
        $this->storyRow($owner);
        $viewer = $this->member('boy');
        $other = $this->member('boy');
        $this->asMember($other)->putJson("/api/v1/home/interactions/{$owner->id}", ['type' => 'interest', 'active' => true])->assertOk();

        $this->asMember($viewer)->getJson('/api/v1/home/stories')->assertOk()->assertJsonPath('data.0.interest_sent', false);
        $this->asMember($owner)->getJson('/api/v1/home/stories/mine')->assertOk()->assertJsonPath('data.0.interest_sent', false);
    }

    public function test_story_owner_can_open_follows_the_profile_page_rules(): void
    {
        // Sign-up's 18+ confirmation is enough: no saved birth date opens; a saved birth date under 18 does not.
        $girlWithBirthDate = $this->member('girl');
        $girlWithoutBirthDate = $this->member('girl');
        $girlWithoutBirthDate->profile->update(['date_of_birth' => null]);
        $unverifiedGirl = $this->member('girl');
        $unverifiedGirl->forceFill(['is_verified' => false])->save();
        $this->storyRow($girlWithBirthDate);
        $this->storyRow($girlWithoutBirthDate);
        $this->storyRow($unverifiedGirl);
        $viewer = $this->member('boy');

        $stories = collect($this->asMember($viewer)->getJson('/api/v1/home/stories')->assertOk()->json('data'))->keyBy('user_id');
        $this->assertTrue($stories[$girlWithBirthDate->id]['author']['can_open']);
        $this->assertTrue($stories[$girlWithoutBirthDate->id]['author']['can_open']);
        if (isset($stories[$unverifiedGirl->id])) {
            $this->assertFalse($stories[$unverifiedGirl->id]['author']['can_open']);
        }
        // The flag matches what the profile page and the interest action really answer.
        $this->getJson("/api/v1/home/profiles/{$girlWithBirthDate->id}")->assertOk();
        $this->getJson("/api/v1/home/profiles/{$girlWithoutBirthDate->id}")->assertOk();
        $this->putJson("/api/v1/home/interactions/{$girlWithoutBirthDate->id}", ['type' => 'interest', 'active' => true])->assertOk();
        $this->getJson("/api/v1/home/profiles/{$unverifiedGirl->id}")->assertNotFound();
    }

    private function asMember(User $user): static
    {
        Auth::forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function member(string $type): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['status' => 'active', 'is_verified' => true]);
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    private function storyRow(User $owner): Story
    {
        return Story::query()->create([
            'user_id' => $owner->id,
            'media_type' => 'image',
            'media_path' => UploadedFile::fake()->image('story.jpg')->store('website/stories', 'local'),
            'status' => 'approved',
            'approved_at' => now()->subHour(),
            'published_at' => now()->subHour(),
            'expires_at' => now()->addDay(),
        ]);
    }
}
