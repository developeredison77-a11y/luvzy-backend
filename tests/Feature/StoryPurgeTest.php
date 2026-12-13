<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Story;
use App\Models\StoryComment;
use App\Models\StoryReport;
use App\Models\StorySetting;
use App\Models\StoryStatusHistory;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Stories\StoryPurger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Deleted and expired stories are removed for good; reported ones are kept for admin review. */
final class StoryPurgeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_member_delete_of_an_unreported_story_purges_row_linked_data_and_file(): void
    {
        $owner = $this->member('girl');
        $viewer = $this->member('boy');
        $story = $this->story($owner);
        $this->link($story, $viewer);

        $this->asMember($owner)->deleteJson("/api/v1/home/stories/{$story->id}")->assertOk()->assertJsonPath('message', __('stories.api.story_deleted'));

        $this->assertNull(Story::withTrashed()->find($story->id));
        Storage::disk('local')->assertMissing($story->media_path);
        foreach (['story_status_histories', 'story_comments', 'story_views', 'story_reactions'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
        // Gone for good: a second delete is a 404.
        $this->deleteJson("/api/v1/home/stories/{$story->id}")->assertNotFound();
    }

    public function test_member_delete_of_a_reported_story_keeps_the_row_and_the_media(): void
    {
        $owner = $this->member('girl');
        $viewer = $this->member('boy');
        $story = $this->story($owner);
        $this->report($story, $viewer);

        $this->asMember($owner)->deleteJson("/api/v1/home/stories/{$story->id}")->assertOk();

        $kept = Story::query()->findOrFail($story->id);
        $this->assertSame('removed', $kept->status);
        $this->assertSame($story->media_path, $kept->media_path);
        Storage::disk('local')->assertExists($story->media_path);
        $this->assertDatabaseHas('story_status_histories', ['story_id' => $story->id, 'to_status' => 'removed', 'admin_user_id' => null, 'reason' => 'Deleted by story owner.']);
        $this->deleteJson("/api/v1/home/stories/{$story->id}")->assertNotFound();
    }

    public function test_prune_purges_expired_unreported_stories_completely_and_keeps_expired_reported_ones(): void
    {
        $owner = $this->member('girl');
        $viewer = $this->member('boy');
        $expired = $this->story($owner, ['expires_at' => now()->subMinute()]);
        $this->link($expired, $viewer);
        $legacy = $this->story($owner, ['expires_at' => null]);
        $reported = $this->story($owner, ['expires_at' => now()->subMinute()]);
        $this->report($reported, $viewer);
        $live = $this->story($owner, ['expires_at' => now()->addHour()]);

        $this->artisan('website:prune-expired-stories')->assertSuccessful();

        foreach ([$expired, $legacy] as $gone) {
            $this->assertNull(Story::withTrashed()->find($gone->id));
            Storage::disk('local')->assertMissing($gone->media_path);
        }
        $this->assertSame(0, DB::table('story_comments')->where('story_id', $expired->id)->count());
        $this->assertSame(0, DB::table('story_status_histories')->where('story_id', $expired->id)->count());
        Storage::disk('local')->assertExists($reported->media_path);
        $this->assertSame($reported->media_path, Story::query()->findOrFail($reported->id)->media_path);
        $this->assertDatabaseHas('story_reports', ['story_id' => $reported->id]);
        Storage::disk('local')->assertExists($live->media_path);
        $this->assertNotNull(Story::query()->find($live->id));
    }

    public function test_prune_purges_legacy_owner_removed_unreported_stories_but_keeps_reported_and_admin_removed_rows(): void
    {
        $owner = $this->member('girl');
        $reporter = $this->member('boy');
        $ownerRemoved = $this->story($owner, ['status' => 'removed']);
        $this->history($ownerRemoved, null);
        $ownerRemovedReported = $this->story($owner, ['status' => 'removed']);
        $this->history($ownerRemovedReported, null);
        $this->report($ownerRemovedReported, $reporter);
        $adminRemoved = $this->story($owner, ['status' => 'removed']);
        $this->history($adminRemoved, AdminUser::query()->create(['name' => 'A', 'email' => 'purge@example.test', 'password' => 'secret-password-123'])->id);

        $this->artisan('website:prune-expired-stories')->assertSuccessful();

        $this->assertNull(Story::withTrashed()->find($ownerRemoved->id));
        Storage::disk('local')->assertMissing($ownerRemoved->media_path);
        // Reported: row and media kept for review.
        $this->assertNotNull(Story::query()->find($ownerRemovedReported->id)?->media_path);
        Storage::disk('local')->assertExists($ownerRemovedReported->media_path);
        // Moderator removal keeps the row (history); only its media is pruned.
        $this->assertNull(Story::query()->findOrFail($adminRemoved->id)->media_path);
    }

    public function test_prune_purges_a_legacy_soft_deleted_story_even_when_it_was_reported(): void
    {
        $owner = $this->member('girl');
        $reporter = $this->member('boy');
        $story = $this->story($owner);
        $report = $this->report($story, $reporter);
        DB::table('story_report_status_histories')->insert(['story_report_id' => $report->id, 'admin_user_id' => null, 'from_status' => 'open', 'to_status' => 'open', 'reason' => 'x', 'created_at' => now()]);
        $story->delete();

        $this->artisan('website:prune-expired-stories')->assertSuccessful();

        $this->assertNull(Story::withTrashed()->find($story->id));
        $this->assertSame(0, DB::table('story_reports')->count());
        $this->assertSame(0, DB::table('story_report_status_histories')->count());
        Storage::disk('local')->assertMissing($story->media_path);
    }

    public function test_owner_delete_of_an_admin_hidden_story_keeps_it_and_it_still_counts_toward_the_cap(): void
    {
        StorySetting::current()->forceFill(['daily_submission_limit' => 1])->save();
        $owner = $this->member('girl');
        $story = $this->story($owner, ['hidden_at' => now()]);

        $this->asMember($owner)->deleteJson("/api/v1/home/stories/{$story->id}")->assertOk();

        $kept = Story::query()->findOrFail($story->id);
        $this->assertSame('removed', $kept->status);
        Storage::disk('local')->assertExists($story->media_path);
        $this->assertDatabaseHas('story_status_histories', ['story_id' => $story->id, 'to_status' => 'removed', 'admin_user_id' => null]);
        $this->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], ['Accept' => 'application/json'])->assertStatus(429);
    }

    public function test_owner_delete_of_an_auto_hidden_reported_story_keeps_it_and_it_still_counts(): void
    {
        StorySetting::current()->forceFill(['daily_submission_limit' => 1])->save();
        $owner = $this->member('girl');
        $story = $this->story($owner, ['hidden_at' => now()]);
        $this->report($story, $this->member('boy'));

        $this->asMember($owner)->deleteJson("/api/v1/home/stories/{$story->id}")->assertOk();

        $this->assertSame('removed', Story::query()->findOrFail($story->id)->status);
        Storage::disk('local')->assertExists($story->media_path);
        $this->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], ['Accept' => 'application/json'])->assertStatus(429);
    }

    public function test_prune_keeps_an_expired_hidden_story_with_its_media(): void
    {
        $owner = $this->member('girl');
        $hidden = $this->story($owner, ['expires_at' => now()->subDay(), 'hidden_at' => now()]);
        $removedHidden = $this->story($owner, ['status' => 'removed', 'hidden_at' => now()]);
        $this->history($removedHidden, null);

        $this->artisan('website:prune-expired-stories')->assertSuccessful();

        Storage::disk('local')->assertExists($hidden->media_path);
        $this->assertNotNull(Story::query()->findOrFail($hidden->id)->media_path);
        Storage::disk('local')->assertExists($removedHidden->media_path);
        $this->assertNotNull(Story::query()->findOrFail($removedHidden->id)->media_path);
    }

    public function test_purge_deletes_the_story_notifications_and_leaves_other_notifications(): void
    {
        $owner = $this->member('girl');
        $story = $this->story($owner);
        $other = $this->story($owner);
        $make = fn (string $type, array $data) => UserNotification::query()->create(['user_id' => $owner->id, 'title' => 't', 'message' => 'm', 'type' => $type, 'data' => $data]);
        $make('story.comment', ['story_id' => $story->id, 'comment_id' => 1]);
        $make('story.reaction', ['story_id' => $story->id, 'actor_id' => 2]);
        $make('story.approved', ['story_id' => $story->id]);
        $keepOther = $make('story.comment', ['story_id' => $other->id]);
        $keepType = $make('chat.message', ['story_id' => $story->id]);

        $this->assertTrue(app(StoryPurger::class)->purge($story));

        $this->assertSame([$keepOther->id, $keepType->id], UserNotification::query()->orderBy('id')->pluck('id')->all());
    }

    public function test_purge_returns_false_and_deletes_nothing_for_a_reported_or_hidden_story_unless_forced(): void
    {
        $owner = $this->member('girl');
        $reported = $this->story($owner);
        $this->report($reported, $this->member('boy'));
        $hidden = $this->story($owner, ['hidden_at' => now()]);
        $purger = app(StoryPurger::class);

        $this->assertFalse($purger->purge($reported));
        $this->assertFalse($purger->purge($hidden));
        $this->assertNotNull(Story::query()->find($reported->id));
        $this->assertNotNull(Story::query()->find($hidden->id));
        $this->assertDatabaseHas('story_reports', ['story_id' => $reported->id]);
        Storage::disk('local')->assertExists($reported->media_path);
        Storage::disk('local')->assertExists($hidden->media_path);

        $this->assertTrue($purger->purge($reported, evenIfProtected: true));
        $this->assertNull(Story::withTrashed()->find($reported->id));
        $this->assertSame(0, DB::table('story_reports')->count());
    }

    private function report(Story $story, User $reporter): StoryReport
    {
        return StoryReport::query()->create(['story_id' => $story->id, 'reporter_user_id' => $reporter->id, 'category' => 'spam', 'status' => 'open', 'priority' => 'normal']);
    }

    private function history(Story $story, ?int $adminId): void
    {
        StoryStatusHistory::query()->create(['story_id' => $story->id, 'admin_user_id' => $adminId, 'from_status' => 'approved', 'to_status' => 'removed', 'reason' => 'x']);
    }

    private function link(Story $story, User $viewer): void
    {
        StoryStatusHistory::query()->create(['story_id' => $story->id, 'admin_user_id' => null, 'from_status' => 'approved', 'to_status' => 'approved', 'reason' => 'x']);
        $comment = StoryComment::query()->create(['story_id' => $story->id, 'user_id' => $viewer->id, 'body' => 'hi']);
        StoryComment::query()->create(['story_id' => $story->id, 'user_id' => $viewer->id, 'parent_id' => $comment->id, 'body' => 'reply']);
        DB::table('story_views')->insert(['story_id' => $story->id, 'user_id' => $viewer->id, 'viewed_at' => now()]);
        DB::table('story_reactions')->insert(['story_id' => $story->id, 'user_id' => $viewer->id, 'reaction' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @param array<string, mixed> $overrides */
    private function story(User $owner, array $overrides = []): Story
    {
        $path = UploadedFile::fake()->image('story.jpg')->store('website/stories', 'local');

        $story = Story::query()->create(array_merge([
            'user_id' => $owner->id,
            'media_type' => 'image',
            'media_path' => $path,
            'status' => 'approved',
            'approved_at' => now()->subHour(),
            'published_at' => now()->subHour(),
            'expires_at' => now()->addDay(),
        ], Arr::except($overrides, ['hidden_at'])));
        if (isset($overrides['hidden_at'])) {
            $story->forceFill(['hidden_at' => $overrides['hidden_at']])->save();
        }

        return $story;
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
}
