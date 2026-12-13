<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\Interest;
use App\Models\Story;
use App\Models\StorySetting;
use App\Models\User;
use App\Models\UserInteraction;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class StoryDynamicTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_pending_story_stays_private_until_an_admin_approves_it(): void
    {
        Storage::fake('local');
        $this->seed(AdminAccessSeeder::class);
        $owner = $this->member('girl');
        $viewer = $this->member('boy');

        // Stories uploaded before instant publishing may still be waiting for review.
        $story = $this->publishedStory($owner, [
            'status' => 'pending', 'approved_at' => null, 'published_at' => null, 'expires_at' => null,
        ]);
        $this->actingAs($owner)->getJson('/api/v1/home/stories/mine')->assertOk()
            ->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.0.expires_at', null);
        $this->actingAs($viewer)->getJson('/api/v1/home/stories')->assertJsonCount(0, 'data');
        $this->get(route('api.website.home.story-media', ['story' => $story->id]))->assertNotFound();

        StorySetting::current()->forceFill(['expiration_days' => 2])->save();
        $admin = $this->loginAsModerator();
        $this->patch('/admin/stories/'.$story->id.'/status', [
            'status' => 'approved',
            'reason' => 'Media and caption reviewed and approved.',
        ])->assertRedirect();

        $approved = $story->fresh();
        $this->assertSame($admin->id, $approved->approved_by);
        $this->assertNotNull($approved->approved_at);
        $this->assertEquals($approved->approved_at, $approved->published_at);
        $this->assertEquals($approved->published_at->copy()->addDays(2), $approved->expires_at);
        $this->actingAs($viewer)->getJson('/api/v1/home/stories')->assertJsonFragment(['id' => $story->id, 'status' => 'approved']);
        $this->get(route('api.website.home.story-media', ['story' => $story->id]))->assertOk();
    }

    public function test_following_feed_lists_favourites_liked_or_sent_interest_and_not_follows(): void
    {
        Storage::fake('local');
        $viewer = $this->member('boy');
        $followed = $this->member('girl');
        $liked = $this->member('girl');
        $other = $this->member('girl');
        $this->publishedStory($followed);
        $likedStory = $this->publishedStory($liked);
        $otherStory = $this->publishedStory($other);
        UserInteraction::query()->create(['user_id' => $viewer->id, 'target_user_id' => $followed->id, 'type' => 'follow']);
        UserInteraction::query()->create(['user_id' => $viewer->id, 'target_user_id' => $liked->id, 'type' => 'like']);

        $this->actingAs($viewer)->getJson('/api/v1/home/stories?filter=all')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson('/api/v1/home/stories?filter=following')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $likedStory->id)
            ->assertJsonPath('data.0.is_following', true);
        $all = collect($this->getJson('/api/v1/home/stories?filter=all')->json('data'))->keyBy('id');
        $this->assertFalse($all[$otherStory->id]['is_following']);

        // A girl's favourites are the boys she sent interest to.
        $girl = $this->member('girl');
        $boy = $this->member('boy');
        $boyStory = $this->publishedStory($boy);
        $this->publishedStory($this->member('boy'));
        Interest::query()->create(['user_id' => $girl->id, 'target_user_id' => $boy->id]);
        $this->actingAs($girl)->getJson('/api/mobile/v1/home/stories?filter=following')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $boyStory->id)
            ->assertJsonPath('data.0.is_following', true);
    }

    public function test_story_feed_cursor_paginates_without_duplicates(): void
    {
        Storage::fake('local');
        $viewer = $this->member('boy');
        for ($index = 0; $index < 41; $index++) {
            $this->publishedStory($this->member('girl'));
        }

        $firstPage = $this->actingAs($viewer)->getJson('/api/v1/home/stories')->assertOk()->assertJsonCount(40, 'data');
        $cursor = $firstPage->json('next_cursor');
        $this->assertIsString($cursor);
        $lastPage = $this->getJson('/api/v1/home/stories?cursor='.urlencode($cursor))->assertOk()->assertJsonCount(1, 'data');
        $this->assertNotSame($firstPage->json('data.0.id'), $lastPage->json('data.0.id'));
        $lastPage->assertJsonPath('next_cursor', null);
    }

    public function test_comments_with_the_same_timestamp_list_newest_id_first(): void
    {
        Storage::fake('local');
        $viewer = $this->member('boy');
        $story = $this->publishedStory($this->member('girl'));
        $this->actingAs($viewer);
        foreach (['one', 'two', 'three'] as $key) {
            $this->postJson("/api/v1/home/stories/{$story->id}/comments", ['body' => 'Comment '.$key, 'idempotency_key' => 'tie-'.$key])->assertCreated();
        }
        DB::table('story_comments')->update(['created_at' => now()->startOfSecond()]);

        $ids = collect($this->getJson("/api/v1/home/stories/{$story->id}/comments")->assertOk()->json('data.data'))->pluck('id')->all();

        $this->assertCount(3, $ids);
        $this->assertSame($ids, collect($ids)->sortDesc()->values()->all());
    }

    public function test_story_views_reactions_comments_replies_and_reports_are_persisted_and_scoped(): void
    {
        Storage::fake('local');
        $viewer = $this->member('boy');
        $author = $this->member('girl');
        $otherAuthor = $this->member('girl');
        $story = $this->publishedStory($author);
        $otherStory = $this->publishedStory($otherAuthor);

        $this->actingAs($viewer);
        $this->postJson("/api/v1/home/stories/{$story->id}/view")->assertOk();
        $this->postJson("/api/v1/home/stories/{$story->id}/view")->assertOk();
        $this->assertDatabaseCount('story_views', 1);

        $this->putJson("/api/v1/home/stories/{$story->id}/reaction", ['reaction' => '🔥', 'active' => true])->assertOk()->assertJsonPath('reaction_count', 1);
        $this->putJson("/api/v1/home/stories/{$story->id}/reaction", ['reaction' => '😍', 'active' => true])->assertOk()->assertJsonPath('reaction_count', 1);
        $this->assertDatabaseHas('story_reactions', ['story_id' => $story->id, 'user_id' => $viewer->id, 'reaction' => '😍']);
        $this->putJson("/api/v1/home/stories/{$story->id}/reaction", ['reaction' => '😍', 'active' => false])->assertOk()->assertJsonPath('reaction_count', 0);

        $comment = $this->postJson("/api/v1/home/stories/{$story->id}/comments", ['body' => 'A comment', 'idempotency_key' => 'root-comment-1'])->assertCreated()->json('data');
        $duplicate = $this->postJson("/api/v1/home/stories/{$story->id}/comments", ['body' => 'A comment', 'idempotency_key' => 'root-comment-1'])->assertOk()->assertJsonPath('duplicate', true);
        $this->assertSame($comment['id'], $duplicate->json('data.id'));
        $this->postJson("/api/v1/home/stories/{$story->id}/comments", ['body' => 'Conflicting retry body', 'idempotency_key' => 'root-comment-1'])->assertConflict();
        $reply = $this->postJson("/api/v1/home/stories/{$story->id}/comments/{$comment['id']}/replies", ['body' => 'A reply', 'idempotency_key' => 'reply-1'])->assertCreated()->json('data');
        $this->getJson("/api/v1/home/stories/{$story->id}/comments/{$comment['id']}/replies")->assertOk()->assertJsonPath('data.data.0.id', $reply['id']);
        $this->postJson("/api/v1/home/stories/{$otherStory->id}/comments/{$comment['id']}/replies", ['body' => 'Cross story', 'idempotency_key' => 'reply-2'])->assertNotFound();

        $this->postJson("/api/v1/home/stories/{$story->id}/reports", ['category' => 'spam'])->assertCreated();
        $this->postJson("/api/v1/home/stories/{$story->id}/reports", ['category' => 'spam'])->assertOk()->assertJsonPath('duplicate', true);
        $this->assertDatabaseCount('story_reports', 1);

        $this->putJson("/api/v1/home/interactions/{$author->id}", ['type' => 'block', 'active' => true])->assertOk();
        $this->getJson("/api/v1/home/stories/{$story->id}")->assertNotFound();
        $this->get(route('api.website.home.story-media', ['story' => $story->id]))->assertNotFound();
    }

    public function test_only_the_comment_author_can_delete_a_comment_and_its_replies_go_with_it(): void
    {
        Storage::fake('local');
        $commenter = $this->member('boy');
        $otherViewer = $this->member('boy');
        $author = $this->member('girl');
        $story = $this->publishedStory($author);
        $otherStory = $this->publishedStory($this->member('girl'));

        $this->actingAs($commenter);
        $comment = $this->postJson("/api/v1/home/stories/{$story->id}/comments", ['body' => 'Root comment', 'idempotency_key' => 'delete-root-1'])->assertCreated()->json('data');
        $reply = $this->postJson("/api/v1/home/stories/{$story->id}/comments/{$comment['id']}/replies", ['body' => 'Reply', 'idempotency_key' => 'delete-reply-1'])->assertCreated()->json('data');

        // Another member, the story author and a mismatched story cannot delete it.
        $this->actingAs($otherViewer)->deleteJson("/api/v1/home/stories/{$story->id}/comments/{$comment['id']}")->assertNotFound();
        $this->actingAs($author)->deleteJson("/api/v1/home/stories/{$story->id}/comments/{$comment['id']}")->assertNotFound();
        $this->actingAs($commenter)->deleteJson("/api/v1/home/stories/{$otherStory->id}/comments/{$comment['id']}")->assertNotFound();
        $this->assertDatabaseHas('story_comments', ['id' => $comment['id'], 'deleted_at' => null]);

        $this->actingAs($commenter)->deleteJson("/api/v1/home/stories/{$story->id}/comments/{$comment['id']}")->assertOk();
        $this->assertSoftDeleted('story_comments', ['id' => $comment['id']]);
        $this->assertSoftDeleted('story_comments', ['id' => $reply['id']]);
        $this->deleteJson("/api/v1/home/stories/{$story->id}/comments/{$comment['id']}")->assertNotFound();
    }

    public function test_rejected_and_expired_stories_are_not_publicly_readable(): void
    {
        Storage::fake('local');
        $viewer = $this->member('boy');
        $author = $this->member('girl');
        $rejected = $this->publishedStory($author, ['status' => 'rejected']);
        $expired = $this->publishedStory($author, ['expires_at' => now()->subSecond()]);

        $this->actingAs($viewer)->getJson('/api/v1/home/stories')->assertJsonMissing(['id' => $rejected->id])->assertJsonMissing(['id' => $expired->id]);
        $this->getJson("/api/v1/home/stories/{$rejected->id}")->assertNotFound();
        $this->getJson("/api/v1/home/stories/{$expired->id}")->assertNotFound();
        $this->get(route('api.website.home.story-media', ['story' => $expired->id]))->assertNotFound();
    }

    public function test_owner_delete_purges_the_story_and_its_private_media(): void
    {
        Storage::fake('local');
        $owner = $this->member('girl');
        $story = $this->publishedStory($owner);
        Event::fake([MemberPageUpdated::class]);
        $this->actingAs($owner)->deleteJson("/api/v1/home/stories/{$story->id}")->assertOk();

        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $owner->id && in_array('stories', $event->resources, true));
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === 0 && $event->audienceRole === 'boy' && in_array('stories', $event->resources, true));
        $this->assertNull(Story::withTrashed()->find($story->id));
        Storage::disk('local')->assertMissing($story->media_path);
        $this->getJson("/api/v1/home/stories/{$story->id}")->assertNotFound();
    }

    private function publishedStory(User $owner, array $overrides = []): Story
    {
        $path = UploadedFile::fake()->image('story.jpg')->store('website/stories', 'local');

        return Story::query()->create(array_merge([
            'user_id' => $owner->id,
            'media_type' => 'image',
            'media_path' => $path,
            'status' => 'approved',
            'approved_at' => now()->subHour(),
            'published_at' => now()->subHour(),
            'expires_at' => now()->addDay(),
        ], $overrides));
    }

    private function member(string $type): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['status' => 'active', 'is_verified' => true]);
        $user->profile()->create([
            'account_type' => $type,
            'date_of_birth' => now()->subYears(25)->toDateString(),
            'city' => 'Test City',
        ]);

        return $user;
    }

    private function loginAsModerator(): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Content Moderator',
            'email' => 'stories-moderator@example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'content-moderator')->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
