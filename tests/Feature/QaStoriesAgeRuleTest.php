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

final class QaStoriesAgeRuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_under_18_viewer_cannot_react_comment_or_fetch_media_on_an_eligible_story(): void
    {
        $owner = $this->member('girl');
        $story = $this->storyRow($owner);
        $minor = $this->member('boy', ['date_of_birth' => now()->subYears(17)->toDateString()]);

        $this->asMember($minor)->get("/api/v1/home/stories/{$story->id}/media")->assertForbidden();
        $this->asMember($minor)->putJson("/api/v1/home/stories/{$story->id}/reaction", ['reaction' => '🔥', 'active' => true])->assertForbidden();
        $this->asMember($minor)->postJson("/api/v1/home/stories/{$story->id}/comments", ['body' => 'hello'])->assertForbidden();
        $this->asMember($minor)->postJson("/api/v1/home/stories/{$story->id}/view")->assertForbidden();

        $this->assertDatabaseCount('story_reactions', 0);
        $this->assertDatabaseCount('story_comments', 0);

        // Control: an adult viewer can fetch the very same media.
        $this->asMember($this->member('boy'))->get("/api/v1/home/stories/{$story->id}/media")->assertOk();
    }

    public function test_viewer_with_blank_birth_date_cannot_react_or_comment(): void
    {
        $story = $this->storyRow($this->member('girl'));
        $viewer = $this->member('boy', ['date_of_birth' => null, 'city' => null]);

        $this->asMember($viewer)->putJson("/api/v1/home/stories/{$story->id}/reaction", ['reaction' => '🔥', 'active' => true])
            ->assertForbidden()->assertJsonPath('code', 'date_of_birth_required');
        $this->asMember($viewer)->postJson("/api/v1/home/stories/{$story->id}/comments", ['body' => 'Nice one'])->assertForbidden();
        $this->assertDatabaseCount('story_reactions', 0);
        $this->assertDatabaseCount('story_comments', 0);
    }

    public function test_every_story_in_the_feed_has_a_working_media_route_for_that_viewer(): void
    {
        $viewer = $this->member('boy', ['city' => null]);
        $visible = [
            $this->storyRow($this->member('girl')),
            $this->storyRow($this->member('girl', ['city' => null])),
            $this->storyRow($this->member('girl', ['date_of_birth' => now()->subYears(18)->toDateString()])),
        ];
        // Never listed: under-18 or undated owner, same-type owner, hidden story.
        $minorStory = $this->storyRow($this->member('girl', ['date_of_birth' => now()->subYears(17)->toDateString()]));
        $sameType = $this->storyRow($this->member('boy'));
        $undated = $this->storyRow($this->member('girl', ['date_of_birth' => null]));
        $hidden = $this->storyRow($this->member('girl'), ['hidden_at' => now()]);

        $response = $this->asMember($viewer)->getJson('/api/v1/home/stories')->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();
        // The feed may group stories per member; fall back to nested stories when present.
        if ($ids === [] || ! in_array($visible[0]->id, $ids, true)) {
            $ids = collect($response->json('data'))->flatMap(fn ($row) => collect($row['stories'] ?? [])->pluck('id'))->all();
        }

        $this->assertNotEmpty($ids);
        foreach ($visible as $story) {
            $this->assertContains($story->id, $ids);
        }
        foreach ([$minorStory, $sameType, $hidden, $undated] as $story) {
            $this->assertNotContains($story->id, $ids);
        }
        foreach ($ids as $id) {
            $this->asMember($viewer)->get("/api/v1/home/stories/{$id}/media")->assertOk();
        }
        foreach ([$minorStory, $sameType, $hidden, $undated] as $story) {
            $this->asMember($viewer)->get("/api/v1/home/stories/{$story->id}/media")->assertNotFound();
        }
    }

    public function test_under_18_owner_is_locked_out_and_nobody_else_sees_their_story(): void
    {
        $minorOwner = $this->member('girl', ['date_of_birth' => now()->subYears(17)->toDateString()]);
        $story = $this->storyRow($minorOwner);

        $this->asMember($minorOwner)->getJson('/api/v1/home/stories/mine')->assertForbidden()->assertJsonPath('code', 'age_restricted');
        $this->asMember($minorOwner)->get("/api/v1/home/stories/{$story->id}/media")->assertForbidden();

        $viewer = $this->member('boy');
        $this->asMember($viewer)->getJson('/api/v1/home/stories')->assertOk()->assertJsonMissing(['id' => $story->id]);
        $this->asMember($viewer)->get("/api/v1/home/stories/{$story->id}/media")->assertNotFound();
        $this->asMember($viewer)->getJson("/api/v1/home/stories/{$story->id}/comments")->assertNotFound();
    }

    public function test_blank_city_owner_story_appears_for_an_opposite_type_viewer(): void
    {
        $owner = $this->member('girl', ['city' => null]);
        $story = $this->storyRow($owner);
        $viewer = $this->member('boy');

        $this->asMember($viewer)->getJson('/api/v1/home/stories')->assertOk()->assertJsonFragment(['id' => $story->id]);
        $this->asMember($viewer)->get("/api/v1/home/stories/{$story->id}/media")->assertOk();
    }

    private function asMember(User $user): static
    {
        Auth::forgetGuards();

        return $this->actingAs($user, 'web');
    }

    /** @param array<string, mixed> $profile */
    private function member(string $type, array $profile = []): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['status' => 'active', 'is_verified' => true]);
        $user->profile()->create(array_merge([
            'account_type' => $type,
            'date_of_birth' => now()->subYears(25)->toDateString(),
            'city' => 'Test City',
        ], $profile));

        return $user;
    }

    private function storyRow(User $owner, array $overrides = []): Story
    {
        $path = UploadedFile::fake()->image('story.jpg')->store('website/stories', 'local');
        $hiddenAt = $overrides['hidden_at'] ?? null;
        unset($overrides['hidden_at']);
        $story = Story::query()->create(array_merge([
            'user_id' => $owner->id,
            'media_type' => 'image',
            'media_path' => $path,
            'status' => 'approved',
            'approved_at' => now()->subHour(),
            'published_at' => now()->subHour(),
            'expires_at' => now()->addDay(),
        ], $overrides));
        if ($hiddenAt !== null) {
            $story->forceFill(['hidden_at' => $hiddenAt])->save();
        }

        return $story;
    }
}
