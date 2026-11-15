<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\City;
use App\Models\CommunityPost;
use App\Models\Story;
use App\Models\User;
use App\Models\UserInteraction;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class WebsiteHomeApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_endpoint_requires_authentication(): void
    {
        $this->getJson('/api/v1/home')->assertUnauthorized();
    }

    public function test_home_returns_only_active_adult_counterpart_profiles_and_owned_interactions(): void
    {
        $viewer = $this->member('boy');
        $eligible = $this->member('girl');
        $minor = $this->member('girl', now()->subYears(17)->toDateString());
        $sameType = $this->member('boy');
        $suspended = $this->member('girl', null, 'suspended');
        UserInteraction::query()->create(['user_id' => $viewer->id, 'target_user_id' => $eligible->id, 'type' => 'like']);
        UserInteraction::query()->create(['user_id' => $eligible->id, 'target_user_id' => $viewer->id, 'type' => 'interest']);
        CommunityPost::query()->create(['user_id' => $eligible->id, 'body' => 'Persisted community update']);

        $this->actingAs($viewer)->getJson('/api/v1/home')->assertOk()
            ->assertJsonPath('profile.id', $viewer->id)
            ->assertJsonPath('people_count', 1)
            ->assertJsonPath('online_count', 0)
            ->assertJsonPath('interest_count', 1)
            ->assertJsonPath('people.0.id', $eligible->id)
            ->assertJsonPath('liked_ids.0', $eligible->id)
            ->assertJsonPath('interested_people.0.id', $eligible->id)
            ->assertJsonPath('posts.0.body', 'Persisted community update')
            ->assertJsonPath('posts.0.author.id', $eligible->id)
            ->assertJsonMissingPath('posts.0.author.age')
            ->assertJsonMissingPath('posts.0.author.city')
            ->assertJsonMissingPath('posts.0.author.bio')
            ->assertJsonMissing(['id' => $minor->id])
            ->assertJsonMissing(['id' => $sameType->id])
            ->assertJsonMissing(['id' => $suspended->id]);
    }

    public function test_profile_detail_is_authenticated_scoped_and_returns_only_public_member_fields(): void
    {
        $viewer = $this->member('boy');
        $target = $this->member('girl');
        $sameType = $this->member('boy');
        $minor = $this->member('girl', now()->subYears(17)->toDateString());
        UserInteraction::query()->create(['user_id' => $viewer->id, 'target_user_id' => $target->id, 'type' => 'interest']);

        $this->getJson("/api/v1/home/profiles/{$target->id}")->assertUnauthorized();
        $this->actingAs($viewer)->getJson("/api/v1/home/profiles/{$target->id}")->assertOk()
            ->assertJsonPath('data.id', $target->id)
            ->assertJsonPath('data.age', 25)
            ->assertJsonPath('interest_sent', true)
            ->assertJsonMissingPath('data.date_of_birth')
            ->assertJsonMissingPath('data.email');
        $this->getJson("/api/v1/home/profiles/{$sameType->id}")->assertNotFound();
        $this->getJson("/api/v1/home/profiles/{$minor->id}")->assertNotFound();

        $incomplete = $this->member('boy');
        $incomplete->profile->forceFill(['date_of_birth' => null, 'city' => null])->save();
        $this->actingAs($incomplete)->getJson("/api/v1/home/profiles/{$target->id}")->assertForbidden();
    }

    public function test_interaction_is_validated_scoped_to_active_counterpart_and_idempotent(): void
    {
        $viewer = $this->member('boy');
        $target = $this->member('girl');
        $other = $this->member('boy');

        $this->actingAs($viewer)->putJson("/api/v1/home/interactions/{$target->id}", ['type' => 'like', 'active' => true])->assertOk();
        $this->putJson("/api/v1/home/interactions/{$target->id}", ['type' => 'like', 'active' => true])->assertOk();
        $this->assertDatabaseCount('user_interactions', 1);
        $this->putJson("/api/v1/home/interactions/{$other->id}", ['type' => 'like', 'active' => true])->assertNotFound();
        $this->putJson("/api/v1/home/interactions/{$target->id}", ['type' => 'admin', 'active' => true])->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->putJson("/api/v1/home/interactions/{$target->id}", ['type' => 'like', 'active' => false])->assertOk();
        $this->assertDatabaseCount('user_interactions', 0);
    }

    public function test_posts_are_validated_and_persisted_to_the_authenticated_author(): void
    {
        $viewer = $this->member('girl');

        $this->actingAs($viewer)->postJson('/api/v1/home/posts', ['body' => '   '])->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->postJson('/api/v1/home/posts', ['body' => str_repeat('x', 241)])->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->postJson('/api/v1/home/posts', ['body' => '  A real update  '])->assertCreated()
            ->assertJsonPath('data.body', 'A real update')
            ->assertJsonPath('data.author.id', $viewer->id)
            ->assertJsonMissingPath('data.author.city');
        $this->assertDatabaseHas('community_posts', ['user_id' => $viewer->id, 'body' => 'A real update']);
    }

    public function test_community_post_author_payload_does_not_disclose_profile_details(): void
    {
        $viewer = $this->member('boy');
        $sameRoleAuthor = $this->member('boy');
        CommunityPost::query()->create(['user_id' => $sameRoleAuthor->id, 'body' => 'Community update']);

        $response = $this->actingAs($viewer)->getJson('/api/v1/home')->assertOk();

        $this->assertSame([
            'id' => $sameRoleAuthor->id,
            'name' => $sameRoleAuthor->name,
        ], $response->json('posts.0.author'));
    }

    public function test_profile_completion_requires_an_adult_birth_date_and_persists_submitted_details(): void
    {
        $viewer = $this->member('girl', null);
        $canonicalCity = City::query()->create([
            'name' => 'Bengaluru', 'state' => 'Karnataka', 'state_code' => 'KA',
            'slug' => 'bengaluru', 'is_active' => true, 'sort_order' => 1,
        ]);

        $this->actingAs($viewer)->patchJson('/api/v1/home/profile', [
            'date_of_birth' => now()->subYears(17)->toDateString(),
            'city' => 'Bengaluru',
        ])->assertUnprocessable()->assertJsonValidationErrors('date_of_birth');
        $this->patchJson('/api/v1/home/profile', [
            'date_of_birth' => now()->subYears(25)->toDateString(),
            'city' => '   ',
        ])->assertUnprocessable()->assertJsonValidationErrors('city');
        $this->patchJson('/api/v1/home/profile', [
            'date_of_birth' => now()->subYears(25)->toDateString(),
            'city' => "\u{00a0}\u{2000}",
        ])->assertUnprocessable()->assertJsonValidationErrors('city');

        $this->patchJson('/api/v1/home/profile', [
            'date_of_birth' => now()->subYears(25)->toDateString(),
            'city' => ' Bengaluru ',
            'bio' => 'A real profile introduction.',
            'occupation' => 'Designer',
            'interests' => ['Travel', 'Music'],
        ])->assertOk();

        $this->assertSame('Bengaluru', $viewer->fresh()->profile->city);
        $this->assertSame($canonicalCity->id, $viewer->fresh()->profile->city_id);
        $this->assertSame(['Travel', 'Music'], $viewer->fresh()->profile->interests);
        $this->actingAs($viewer->fresh())->getJson('/api/v1/home')->assertJsonPath('profile.age', 25);
    }

    public function test_incomplete_and_underage_viewers_cannot_discover_members_or_use_member_actions(): void
    {
        Storage::fake('local');
        $target = $this->member('girl');
        $story = Story::query()->create([
            'user_id' => $target->id,
            'media_type' => 'image',
            'media_path' => UploadedFile::fake()->image('target.png')->store('website/stories', 'local'),
            'status' => 'active',
            'expires_at' => now()->addHours(2),
        ]);
        $target->forceFill(['profile_image_path' => 'website/profiles/target.jpg'])->save();
        Storage::disk('local')->put('website/profiles/target.jpg', 'profile');
        CommunityPost::query()->create(['user_id' => $target->id, 'body' => 'Visible only to eligible members']);

        $incomplete = $this->member('boy');
        $incomplete->profile->forceFill(['date_of_birth' => null, 'city' => null])->save();
        $underage = $this->member('boy', now()->subYears(17)->toDateString());

        foreach ([$incomplete, $underage] as $viewer) {
            $this->actingAs($viewer)->getJson('/api/v1/home')->assertOk()
                ->assertJsonPath('profile_complete', false)
                ->assertJsonCount(0, 'people')
                ->assertJsonCount(0, 'stories')
                ->assertJsonCount(0, 'posts');
            $this->get(route('api.website.home.story-media', ['story' => $story->id]))->assertForbidden();
            $this->get(route('api.website.home.profile-photo', ['user' => $target->id]))->assertForbidden();
            $this->postJson('/api/v1/home/posts', ['body' => 'Not eligible'])->assertForbidden();
            $this->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('blocked.png')], ['Accept' => 'application/json'])->assertForbidden();
            $this->putJson("/api/v1/home/interactions/{$target->id}", ['type' => 'like', 'active' => true])->assertForbidden();
            $this->patchJson('/api/v1/home/presence', ['online' => true])->assertForbidden();
        }
    }

    public function test_story_upload_is_validated_persisted_privately_and_requires_auth_to_read(): void
    {
        Storage::fake('local');
        $viewer = $this->member('girl');

        $this->actingAs($viewer)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->create('bad.svg', 10, 'image/svg+xml')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('media');
        $response = $this->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('moment.jpg'), 'caption' => 'A real moment'], ['Accept' => 'application/json']);
        $response->assertCreated()->assertJsonPath('data.caption', 'A real moment');

        $storyId = $response->json('data.id');
        $story = Story::query()->findOrFail($storyId);
        Storage::disk('local')->assertExists($story->media_path);
        Auth::forgetGuards();
        $this->getJson($response->json('data.media_url'))->assertUnauthorized();
        $this->actingAs($viewer)->get($response->json('data.media_url'))->assertOk();
    }

    public function test_story_upload_enforces_a_rolling_per_account_storage_limit(): void
    {
        Storage::fake('local');
        $viewer = $this->member('girl');
        $viewer->stories()->create([
            'media_type' => 'video',
            'media_size_bytes' => 50 * 1024 * 1024,
            'media_path' => 'website/stories/at-limit.mp4',
            'status' => 'active',
            'expires_at' => now()->addHours(12),
        ]);

        $this->actingAs($viewer)
            ->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('moment.jpg')], ['Accept' => 'application/json'])
            ->assertTooManyRequests();

        $this->assertDatabaseCount('stories', 1);
    }

    public function test_expired_website_story_cleanup_removes_private_media_and_record(): void
    {
        Storage::fake('local');
        $viewer = $this->member('girl');
        $expiredPath = 'website/stories/expired.jpg';
        $activePath = 'website/stories/active.jpg';
        Storage::disk('local')->put($expiredPath, 'expired');
        Storage::disk('local')->put($activePath, 'active');
        $expired = $viewer->stories()->create([
            'media_type' => 'image', 'media_size_bytes' => 7, 'media_path' => $expiredPath,
            'status' => 'active', 'expires_at' => now()->subMinute(),
        ]);
        DB::table('story_status_histories')->insert([
            'story_id' => $expired->id, 'admin_user_id' => null, 'from_status' => 'active',
            'to_status' => 'active', 'reason' => 'Moderation review retained', 'created_at' => now(),
        ]);
        $active = $viewer->stories()->create([
            'media_type' => 'image', 'media_size_bytes' => 6, 'media_path' => $activePath,
            'status' => 'active', 'expires_at' => now()->addHour(),
        ]);
        $noExpiryPath = 'website/stories/no-expiry.jpg';
        Storage::disk('local')->put($noExpiryPath, 'no expiry');
        $noExpiry = $viewer->stories()->create([
            'media_type' => 'image', 'media_size_bytes' => 9, 'media_path' => $noExpiryPath,
            'status' => 'active', 'expires_at' => null,
        ]);

        $this->actingAs($viewer)->getJson('/api/v1/home')->assertJsonMissing(['id' => $noExpiry->id]);
        $this->get(route('api.website.home.story-media', ['story' => $noExpiry->id]))->assertNotFound();

        $this->artisan('website:prune-expired-stories')->assertExitCode(0);

        Storage::disk('local')->assertMissing($expiredPath);
        Storage::disk('local')->assertMissing($noExpiryPath);
        Storage::disk('local')->assertExists($activePath);
        $this->assertDatabaseHas('stories', ['id' => $expired->id, 'media_path' => null]);
        $this->assertDatabaseHas('stories', ['id' => $noExpiry->id, 'media_path' => null]);
        $this->assertDatabaseHas('stories', ['id' => $active->id]);
        $this->assertDatabaseHas('story_status_histories', ['story_id' => $expired->id, 'reason' => 'Moderation review retained']);
    }

    public function test_expired_story_cleanup_retains_path_when_storage_deletion_fails(): void
    {
        $viewer = $this->member('girl');
        $path = 'website/stories/retry-delete.jpg';
        $story = $viewer->stories()->create([
            'media_type' => 'image', 'media_size_bytes' => 12, 'media_path' => $path,
            'status' => 'active', 'expires_at' => now()->subMinute(),
        ]);
        $disk = \Mockery::mock(Filesystem::class);
        $disk->shouldReceive('delete')->once()->with($path)->andReturn(false);
        $disk->shouldReceive('exists')->once()->with($path)->andReturn(true);
        $disk->shouldReceive('allFiles')->once()->with('website/stories')->andReturn([]);
        Storage::shouldReceive('disk')->twice()->with('local')->andReturn($disk);

        $this->artisan('website:prune-expired-stories')->assertExitCode(0);

        $this->assertDatabaseHas('stories', ['id' => $story->id, 'media_path' => $path]);
    }

    public function test_expired_story_cleanup_removes_stale_unreferenced_uploads(): void
    {
        Storage::fake('local');
        $orphanPath = 'website/stories/orphan.jpg';
        Storage::disk('local')->put($orphanPath, 'orphaned media');
        touch(Storage::disk('local')->path($orphanPath), now()->subDays(2)->timestamp);

        $this->artisan('website:prune-expired-stories')->assertExitCode(0);

        Storage::disk('local')->assertMissing($orphanPath);
    }

    public function test_story_reactions_and_comments_are_validated_persisted_and_scoped_to_visible_stories(): void
    {
        Storage::fake('local');
        $author = $this->member('girl');
        $viewer = $this->member('boy');
        $sameRoleViewer = $this->member('girl');
        $story = Story::query()->create([
            'user_id' => $author->id,
            'media_type' => 'image',
            'media_path' => UploadedFile::fake()->image('story.png')->store('website/stories', 'local'),
            'status' => 'active',
            'expires_at' => now()->addHours(2),
        ]);
        $withoutCity = $this->member('girl');
        $withoutCity->profile->forceFill(['city' => null])->save();
        $withoutCity->forceFill(['profile_image_path' => 'website/profiles/no-city.jpg'])->save();
        $hiddenStory = Story::query()->create([
            'user_id' => $withoutCity->id,
            'media_type' => 'image',
            'media_path' => UploadedFile::fake()->image('hidden.png')->store('website/stories', 'local'),
            'status' => 'active',
            'expires_at' => now()->addHours(2),
        ]);
        $unicodeBlankCity = $this->member('girl');
        $unicodeBlankCity->profile->forceFill(['city' => "\u{2000}\u{00a0}"])->save();
        $unicodeBlankStory = Story::query()->create([
            'user_id' => $unicodeBlankCity->id,
            'media_type' => 'image',
            'media_path' => UploadedFile::fake()->image('unicode-blank.png')->store('website/stories', 'local'),
            'status' => 'active',
            'expires_at' => now()->addHours(2),
        ]);
        $otherCity = $this->member('girl');
        $otherCity->profile->forceFill(['city' => 'Another City'])->save();
        $otherCity->forceFill(['profile_image_path' => 'website/profiles/other-city.jpg'])->save();
        Storage::disk('local')->put('website/profiles/other-city.jpg', 'profile photo');
        $otherCityStory = Story::query()->create([
            'user_id' => $otherCity->id,
            'media_type' => 'image',
            'media_path' => UploadedFile::fake()->image('other-city.png')->store('website/stories', 'local'),
            'status' => 'active',
            'expires_at' => now()->addHours(2),
        ]);
        $canonicalCity = City::query()->create([
            'name' => 'Canonical City', 'state' => 'Karnataka', 'state_code' => 'KA',
            'slug' => 'canonical-city', 'is_active' => true, 'sort_order' => 1,
        ]);
        $cityIdOnly = $this->member('girl');
        $cityIdOnly->profile->forceFill(['city' => null, 'city_id' => $canonicalCity->id])->save();
        $cityIdOnly->forceFill(['profile_image_path' => 'website/profiles/canonical-city.jpg'])->save();
        Storage::disk('local')->put('website/profiles/canonical-city.jpg', 'profile photo');

        $this->actingAs($viewer)->putJson("/api/v1/home/stories/{$story->id}/reaction", ['reaction' => '❤️', 'active' => true])->assertOk();
        $this->putJson("/api/v1/home/stories/{$story->id}/reaction", ['reaction' => '<script>', 'active' => true])->assertUnprocessable()->assertJsonValidationErrors('reaction');
        $this->postJson("/api/v1/home/stories/{$story->id}/comments", ['body' => '  '])->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->postJson("/api/v1/home/stories/{$story->id}/comments", ['body' => 'A database-backed reply'])->assertCreated();
        $this->getJson('/api/v1/home')
            ->assertJsonFragment(['id' => $story->id, 'reaction' => '❤️', 'reaction_count' => 1])
            ->assertJsonFragment(['body' => 'A database-backed reply']);

        $this->actingAs($sameRoleViewer)->putJson("/api/v1/home/stories/{$story->id}/reaction", ['reaction' => '👍', 'active' => true])->assertNotFound();
        $this->actingAs($viewer);
        $this->get(route('api.website.home.story-media', ['story' => $hiddenStory->id]))->assertNotFound();
        $this->getJson('/api/v1/home')->assertJsonMissing(['id' => $unicodeBlankCity->id]);
        $this->get(route('api.website.home.story-media', ['story' => $unicodeBlankStory->id]))->assertNotFound();
        $this->get(route('api.website.home.profile-photo', ['user' => $withoutCity->id]))->assertNotFound();
        $this->getJson('/api/v1/home')->assertJsonFragment(['id' => $otherCity->id]);
        $this->get(route('api.website.home.story-media', ['story' => $otherCityStory->id]))->assertOk();
        $this->get(route('api.website.home.profile-photo', ['user' => $otherCity->id]))->assertOk();
        $this->getJson('/api/v1/home')->assertJsonFragment(['id' => $cityIdOnly->id, 'city' => 'Canonical City']);
        $this->get(route('api.website.home.profile-photo', ['user' => $cityIdOnly->id]))->assertOk();
        $this->actingAs($viewer)->putJson("/api/v1/home/stories/{$story->id}/reaction", ['reaction' => '❤️', 'active' => false])->assertOk();
        $this->assertDatabaseMissing('story_reactions', ['story_id' => $story->id, 'user_id' => $viewer->id]);
    }

    private function member(string $type, ?string $dateOfBirth = null, string $status = 'active'): User
    {
        $user = User::factory()->create(['status' => $status]);
        $user->profile()->create([
            'account_type' => $type,
            'date_of_birth' => $dateOfBirth ?? now()->subYears(25)->toDateString(),
            'city' => 'Test City',
            'bio' => 'Database-backed profile bio',
            'occupation' => 'Database-backed occupation',
            'interests' => ['Reading'],
        ]);

        return $user;
    }
}
