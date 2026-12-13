<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CommunityPost;
use App\Models\Interest;
use App\Models\Story;
use App\Models\StorySetting;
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
        Interest::query()->create(['user_id' => $eligible->id, 'target_user_id' => $viewer->id]);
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
        Interest::query()->create(['user_id' => $viewer->id, 'target_user_id' => $target->id]);
        UserInteraction::query()->create(['user_id' => $target->id, 'target_user_id' => $viewer->id, 'type' => 'follow']);

        $this->getJson("/api/v1/home/profiles/{$target->id}")->assertUnauthorized();
        $this->actingAs($viewer)->getJson("/api/v1/home/profiles/{$target->id}")->assertOk()
            ->assertJsonPath('data.id', $target->id)
            ->assertJsonPath('data.age', 25)
            ->assertJsonPath('interest_sent', true)
            ->assertJsonPath('following', false)
            ->assertJsonMissingPath('data.date_of_birth')
            ->assertJsonMissingPath('data.email');
        UserInteraction::query()->create(['user_id' => $viewer->id, 'target_user_id' => $target->id, 'type' => 'follow']);
        $this->getJson("/api/v1/home/profiles/{$target->id}")->assertOk()
            ->assertJsonPath('following', true);
        $this->getJson("/api/mobile/v1/home/profiles/{$target->id}")->assertOk()
            ->assertJsonPath('following', true);
        $this->getJson("/api/v1/home/profiles/{$sameType->id}")->assertNotFound();
        $this->getJson("/api/v1/home/profiles/{$minor->id}")->assertNotFound();

        $incomplete = $this->member('boy');
        $incomplete->profile->forceFill(['date_of_birth' => null, 'city' => null])->save();
        $this->actingAs($incomplete)->getJson("/api/v1/home/profiles/{$target->id}")->assertOk()
            ->assertJsonPath('data.id', $target->id);
    }

    public function test_explore_returns_verified_adult_counterpart_profiles_for_each_viewer_role(): void
    {
        $girlViewer = $this->member('girl');
        $girlViewer->profile->forceFill(['city' => null])->save();
        $verifiedBoy = $this->member('boy');
        $verifiedBoy->profile->forceFill(['date_of_birth' => null, 'city' => null])->save();
        $unverifiedBoy = $this->member('boy');
        $unverifiedBoy->profile->forceFill(['date_of_birth' => null, 'city' => null])->save();
        $unverifiedBoy->forceFill(['is_verified' => false])->save();
        $unverifiedBoy->forceFill(['profile_image_path' => 'profiles/unverified.jpg'])->save();
        $sameRoleGirl = $this->member('girl');

        $this->getJson('/api/v1/home/explore')->assertUnauthorized();
        $this->actingAs($girlViewer)->getJson('/api/v1/home/explore')->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $verifiedBoy->id)
            ->assertJsonPath('data.0.role', 'boy')
            ->assertJsonPath('data.0.verified', true)
            ->assertJsonMissing(['id' => $unverifiedBoy->id])
            ->assertJsonMissing(['id' => $sameRoleGirl->id]);
        $girlViewer->profile->forceFill(['city' => 'Pune'])->save();
        $this->actingAs($girlViewer)->getJson("/api/v1/home/profiles/{$unverifiedBoy->id}")->assertNotFound();
        $this->get("/api/v1/home/profiles/{$unverifiedBoy->id}/photo")->assertNotFound();

        $boyViewer = $this->member('boy');
        $boyViewer->profile->forceFill(['date_of_birth' => null, 'city' => null])->save();
        $verifiedGirl = $this->member('girl');
        $verifiedGirl->profile->forceFill(['city' => null])->save();
        $unverifiedGirl = $this->member('girl');
        $unverifiedGirl->profile->forceFill(['city' => null])->save();
        $unverifiedGirl->forceFill(['is_verified' => false])->save();
        $this->actingAs($boyViewer)->getJson('/api/v1/home/explore')->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonFragment(['id' => $girlViewer->id, 'role' => 'girl', 'verified' => true])
            ->assertJsonFragment(['id' => $sameRoleGirl->id, 'role' => 'girl', 'verified' => true])
            ->assertJsonFragment(['id' => $verifiedGirl->id, 'role' => 'girl', 'verified' => true])
            ->assertJsonMissing(['id' => $unverifiedGirl->id]);
    }

    public function test_explore_filters_and_load_more_use_verified_database_profiles(): void
    {
        $viewer = $this->member('boy');
        $profiles = [];
        for ($index = 1; $index <= 9; $index++) {
            $profile = $this->member('girl', now()->subYears(23)->toDateString());
            $profile->profile->forceFill([
                'city' => 'Pune',
                'occupation' => 'Composer '.$index,
                'interests' => ['Music'],
            ])->save();
            $profiles[] = $profile;
        }
        $otherCity = $this->member('girl', now()->subYears(23)->toDateString());
        $otherCity->profile->forceFill(['city' => 'Delhi', 'interests' => ['Music']])->save();
        $unverified = $this->member('girl', now()->subYears(23)->toDateString());
        $unverified->forceFill(['is_verified' => false])->save();

        $this->actingAs($viewer)->getJson('/api/v1/home/explore?age_range=18-24&interest=Music&actions[]=chat&city=Pune&q=Composer')
            ->assertOk()
            ->assertJsonPath('meta.total', 9)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonCount(8, 'data')
            ->assertJsonPath('data.0.available_actions.0', 'video')
            ->assertJsonPath('filters.cities', ['Delhi', 'Pune'])
            ->assertJsonPath('filters.interests', ['Music'])
            ->assertJsonFragment(['id' => $profiles[0]->id])
            ->assertJsonMissing(['id' => $unverified->id]);

        $this->getJson('/api/v1/home/explore?page=2&city=Pune')->assertOk()
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonCount(1, 'data');
    }

    public function test_explore_sorts_by_display_order_by_default_and_newest_first_on_request(): void
    {
        $viewer = $this->member('boy');
        $oldFirst = $this->member('girl', now()->subYears(23)->toDateString());
        $newSecond = $this->member('girl', now()->subYears(23)->toDateString());
        $oldFirst->forceFill(['order_number' => 1, 'created_at' => now()->subDays(10)])->save();
        $newSecond->forceFill(['order_number' => 2, 'created_at' => now()->subDay()])->save();

        $ids = fn (string $url): array => array_column($this->actingAs($viewer)->getJson($url)->assertOk()->json('data'), 'id');

        $this->assertSame([$oldFirst->id, $newSecond->id], $ids('/api/v1/home/explore'));
        $this->assertSame([$oldFirst->id, $newSecond->id], $ids('/api/v1/home/explore?sort=recommended'));
        $this->assertSame([$newSecond->id, $oldFirst->id], $ids('/api/v1/home/explore?sort=recent'));
        $this->assertSame([$newSecond->id, $oldFirst->id], $ids('/api/mobile/v1/home/explore?sort=recent'));
        $this->actingAs($viewer)->getJson('/api/v1/home/explore?sort=oldest')->assertUnprocessable()->assertJsonValidationErrors('sort');
    }

    public function test_explore_filter_options_list_cities_and_interests_of_visible_counterparts_only(): void
    {
        $viewer = $this->member('boy');
        $pune = $this->member('girl');
        $pune->profile->forceFill(['city' => 'Pune', 'interests' => ['Travel', 'Music']])->save();
        $kochi = $this->member('girl');
        $kochi->profile->forceFill(['city' => 'Kochi', 'interests' => ['Music', 'Travel', ' ', 42, 'insta @me']])->save();
        $planless = $this->member('girl');
        $planless->forceFill(['is_paid_host' => true, 'host_call_plan_id' => null])->save();
        $planless->profile->forceFill(['city' => 'Planless', 'interests' => ['Planless', 'insta @me']])->save();
        $minor = $this->member('girl', now()->subYears(17)->toDateString());
        $minor->profile->forceFill(['city' => 'Minorville', 'interests' => ['Minor', 'insta @me']])->save();
        $hidden = $this->member('girl');
        $hidden->forceFill(['explore_visible' => false])->save();
        $hidden->profile->forceFill(['city' => 'Hiddenpur', 'interests' => ['Secret']])->save();
        $unverified = $this->member('girl');
        $unverified->forceFill(['is_verified' => false])->save();
        $unverified->profile->forceFill(['city' => 'Unverified Town', 'interests' => ['Unverified']])->save();
        $suspended = $this->member('girl', null, 'suspended');
        $suspended->profile->forceFill(['city' => 'Suspended City', 'interests' => ['Suspended']])->save();
        $sameRole = $this->member('boy');
        $sameRole->profile->forceFill(['city' => 'Boytown', 'interests' => ['Cricket', 'Reading']])->save();

        $this->actingAs($viewer)->getJson('/api/mobile/v1/home/explore')->assertOk()
            ->assertJsonPath('filters.cities', ['Kochi', 'Pune'])
            ->assertJsonPath('filters.interests', ['Music', 'Travel']);

        // A girl viewer gets the boys' choices.
        $this->actingAs($pune)->getJson('/api/mobile/v1/home/explore')->assertOk()
            ->assertJsonPath('filters.cities', ['Boytown', 'Test City'])
            // Only interests two or more members share: Cricket is one member's own entry.
            ->assertJsonPath('filters.interests', ['Reading']);
    }

    public function test_favorites_only_explore_returns_verified_counterpart_likes_and_interests(): void
    {
        $girlViewer = $this->member('girl');
        $likedBoy = $this->member('boy');
        $interestedBoy = $this->member('boy');
        $unlikedBoy = $this->member('boy');
        $unverifiedBoy = $this->member('boy');
        $unverifiedBoy->forceFill(['is_verified' => false])->save();
        UserInteraction::query()->create(['user_id' => $girlViewer->id, 'target_user_id' => $likedBoy->id, 'type' => 'like']);
        Interest::query()->create(['user_id' => $girlViewer->id, 'target_user_id' => $interestedBoy->id]);

        $this->actingAs($girlViewer)->getJson('/api/v1/home/explore?favorites_only=1&per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('filters.cities', ['Test City'])
            ->assertJsonPath('filters.interests', ['Reading'])
            ->assertJsonPath('data.0.role', 'boy')
            ->assertJsonMissing(['id' => $unlikedBoy->id])
            ->assertJsonMissing(['id' => $unverifiedBoy->id]);
        $this->getJson('/api/v1/home/explore?favorites_only=1&page=2&per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonCount(1, 'data');

        $boyViewer = $this->member('boy');
        $likedGirl = $this->member('girl');
        $interestedGirl = $this->member('girl');
        Interest::query()->create(['user_id' => $boyViewer->id, 'target_user_id' => $interestedGirl->id]);
        UserInteraction::query()->create(['user_id' => $boyViewer->id, 'target_user_id' => $likedGirl->id, 'type' => 'like']);

        // A like (Home's heart) and an interest (profile page) are one "interested" state for both profile types.
        $ids = collect($this->actingAs($boyViewer)->getJson('/api/v1/home/explore?favorites_only=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->json('data'))->pluck('id')->sort()->values()->all();
        $this->assertSame(collect([$likedGirl->id, $interestedGirl->id])->sort()->values()->all(), $ids);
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
            $this->get(route('api.website.home.story-media', ['story' => $story->id]))->assertNotFound();
            $this->get(route('api.website.home.profile-photo', ['user' => $target->id]))
                ->assertStatus($viewer->is($incomplete) ? 200 : 403);
            $this->postJson('/api/v1/home/posts', ['body' => 'Not eligible'])->assertForbidden();
            // Stories accept a blank date of birth and city (18+ confirmed at sign-up); a saved under-18 date is refused.
            $this->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('blocked.png')], ['Accept' => 'application/json'])
                ->assertStatus($viewer->is($incomplete) ? 201 : 403);
            $this->putJson("/api/v1/home/interactions/{$target->id}", ['type' => 'like', 'active' => true])
                ->assertStatus($viewer->is($incomplete) ? 200 : 403);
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
        StorySetting::current()->forceFill(['daily_submission_limit' => 1])->save();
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
            'status' => 'active', 'published_at' => now()->subDay(), 'expires_at' => now()->subMinute(),
        ]);
        DB::table('story_status_histories')->insert([
            'story_id' => $expired->id, 'admin_user_id' => null, 'from_status' => 'active',
            'to_status' => 'active', 'reason' => 'Moderation review retained', 'created_at' => now(),
        ]);
        $active = $viewer->stories()->create([
            'media_type' => 'image', 'media_size_bytes' => 6, 'media_path' => $activePath,
            'status' => 'active', 'published_at' => now(), 'expires_at' => now()->addHour(),
        ]);
        $pendingPath = 'website/stories/pending.jpg';
        Storage::disk('local')->put($pendingPath, 'pending');
        $pending = $viewer->stories()->create([
            'media_type' => 'image', 'media_size_bytes' => 9, 'media_path' => $pendingPath,
            'status' => 'pending', 'expires_at' => null,
        ]);

        $this->actingAs($viewer)->getJson('/api/v1/home')->assertJsonMissing(['id' => $pending->id]);
        $this->get(route('api.website.home.story-media', ['story' => $pending->id]))->assertOk();

        $this->artisan('website:prune-expired-stories')->assertExitCode(0);

        Storage::disk('local')->assertMissing($expiredPath);
        Storage::disk('local')->assertExists($pendingPath);
        Storage::disk('local')->assertExists($activePath);
        $this->assertDatabaseMissing('stories', ['id' => $expired->id]);
        $this->assertDatabaseHas('stories', ['id' => $pending->id, 'media_path' => $pendingPath, 'status' => 'pending']);
        $this->assertDatabaseHas('stories', ['id' => $active->id]);
        $this->assertDatabaseMissing('story_status_histories', ['story_id' => $expired->id]);
    }

    public function test_expired_story_cleanup_purges_the_row_even_when_storage_deletion_fails(): void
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

        // The row is gone; the file is left for the unreferenced-upload sweep.
        $this->assertDatabaseMissing('stories', ['id' => $story->id]);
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
            'published_at' => now(),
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
            'published_at' => now(),
            'expires_at' => now()->addHours(2),
        ]);
        $unicodeBlankCity = $this->member('girl');
        $unicodeBlankCity->profile->forceFill(['city' => "\u{2000}\u{00a0}"])->save();
        $unicodeBlankStory = Story::query()->create([
            'user_id' => $unicodeBlankCity->id,
            'media_type' => 'image',
            'media_path' => UploadedFile::fake()->image('unicode-blank.png')->store('website/stories', 'local'),
            'status' => 'active',
            'published_at' => now(),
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
            'published_at' => now(),
            'expires_at' => now()->addHours(2),
        ]);
        $freeTextCity = $this->member('girl');
        $freeTextCity->profile->forceFill(['city' => 'Canonical City'])->save();
        $freeTextCity->forceFill(['profile_image_path' => 'website/profiles/canonical-city.jpg'])->save();
        Storage::disk('local')->put('website/profiles/canonical-city.jpg', 'profile photo');

        $this->actingAs($viewer)->putJson("/api/v1/home/stories/{$story->id}/reaction", ['reaction' => '❤️', 'active' => true])->assertOk();
        $this->putJson("/api/v1/home/stories/{$story->id}/reaction", ['reaction' => '<script>', 'active' => true])->assertUnprocessable()->assertJsonValidationErrors('reaction');
        $this->postJson("/api/v1/home/stories/{$story->id}/comments", ['body' => '  '])->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->postJson("/api/v1/home/stories/{$story->id}/comments", ['body' => 'A database-backed reply'])->assertCreated();
        $this->getJson('/api/v1/home')
            ->assertJsonFragment(['id' => $story->id, 'reaction' => '❤️', 'reaction_count' => 1])
            ->assertJsonFragment(['body' => 'A database-backed reply']);

        $this->actingAs($sameRoleViewer)->putJson("/api/v1/home/stories/{$story->id}/reaction", ['reaction' => '😢', 'active' => true])->assertNotFound();
        $this->actingAs($viewer);
        $this->get(route('api.website.home.story-media', ['story' => $hiddenStory->id]))->assertOk();
        $this->getJson('/api/v1/home')->assertJsonMissing(['id' => $unicodeBlankCity->id]);
        // Stories do not need a city (2026-11-20 decision), so a blank-city member's story is still shown.
        $this->get(route('api.website.home.story-media', ['story' => $unicodeBlankStory->id]))->assertOk();
        $this->get(route('api.website.home.profile-photo', ['user' => $withoutCity->id]))->assertNotFound();
        $this->getJson('/api/v1/home')->assertJsonFragment(['id' => $otherCity->id]);
        $this->get(route('api.website.home.story-media', ['story' => $otherCityStory->id]))->assertOk();
        $this->get(route('api.website.home.profile-photo', ['user' => $otherCity->id]))->assertOk();
        $this->getJson('/api/v1/home')->assertJsonFragment(['id' => $freeTextCity->id, 'city' => 'Canonical City']);
        $this->get(route('api.website.home.profile-photo', ['user' => $freeTextCity->id]))->assertOk();
        $this->actingAs($viewer)->putJson("/api/v1/home/stories/{$story->id}/reaction", ['reaction' => '❤️', 'active' => false])->assertOk();
        $this->assertDatabaseMissing('story_reactions', ['story_id' => $story->id, 'user_id' => $viewer->id]);
    }

    private function member(string $type, ?string $dateOfBirth = null, string $status = 'active'): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['status' => $status, 'is_verified' => true]);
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
