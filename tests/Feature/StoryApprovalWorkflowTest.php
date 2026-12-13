<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Events\StoryExpired;
use App\Models\AdminAuditLog;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\Story;
use App\Models\StorySetting;
use App\Models\StoryStatusHistory;
use App\Models\User;
use App\Models\UserInteraction;
use App\Models\UserNotification;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every new story waits for an admin: hidden from members until approved, expiry counted from approval, rejected
 * stories never public, stale pending stories auto-rejected, long-rejected ones purged.
 */
final class StoryApprovalWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const JSON = ['Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(AdminAccessSeeder::class);
        $this->seed(NotificationTemplateSeeder::class);
        StorySetting::current()->forceFill(['expiration_days' => 2, 'daily_submission_limit' => 5])->save();
        config(['stories.pending_max_age_days' => 7, 'stories.rejected_retention_days' => 30]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, array{string, string}> */
    public static function directions(): array
    {
        return ['boy posts, girl watches' => ['boy', 'girl'], 'girl posts, boy watches' => ['girl', 'boy']];
    }

    #[DataProvider('directions')]
    public function test_pending_story_is_hidden_from_everyone_but_its_owner_until_approved_then_expires_from_approval(string $ownerType, string $viewerType): void
    {
        $uploadedAt = Carbon::parse('2026-12-01 10:00:00', 'UTC');
        Carbon::setTestNow($uploadedAt);
        $owner = $this->member($ownerType);
        $viewer = $this->member($viewerType);
        $sameType = $this->member($ownerType);

        $id = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg'), 'caption' => 'Hi'], self::JSON)
            ->assertCreated()->assertJsonPath('moderation_status', 'pending')->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.expires_at', null)->json('data.id');

        // Hidden from the audience on every surface, media included.
        $this->assertHiddenFrom($viewer, $id);
        $this->assertHiddenFrom($sameType, $id);
        // The owner still sees it, as pending.
        $this->asMember($owner)->getJson('/api/v1/home/stories/mine')->assertOk()->assertJsonPath('data.0.status', 'pending');
        $this->getJson("/api/v1/home/stories/{$id}")->assertOk()->assertJsonPath('data.status', 'pending');
        $this->get("/api/v1/home/stories/{$id}/media")->assertOk();

        // An admin approves five hours later: the countdown starts now, not at upload.
        $approvedAt = $uploadedAt->copy()->addHours(5);
        Carbon::setTestNow($approvedAt);
        $this->approveAsAdmin($id)->assertRedirect();
        $story = Story::query()->findOrFail($id);
        $this->assertSame('approved', $story->status);
        $this->assertEquals($approvedAt, $story->approved_at);
        $this->assertEquals($approvedAt, $story->published_at);
        $this->assertEquals($approvedAt->copy()->addDays(2), $story->expires_at);
        $this->assertNotNull($story->approved_by);

        $this->asMember($viewer)->getJson('/api/v1/home/stories')->assertOk()->assertJsonFragment(['id' => $id]);
        $this->getJson("/api/v1/home/stories/{$id}")->assertOk()->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.approved_at', $approvedAt->toISOString())->assertJsonPath('data.rejection_reason', null);
        $this->get("/api/v1/home/stories/{$id}/media")->assertOk();
        // Same account type still never sees it (viewers see the opposite type).
        $this->asMember($sameType)->getJson('/api/v1/home/stories')->assertOk()->assertJsonMissing(['id' => $id]);

        // It expires two days after approval, not two days after upload.
        Carbon::setTestNow($uploadedAt->copy()->addDays(2)->addHour());
        $this->asMember($viewer)->getJson('/api/v1/home/stories')->assertOk()->assertJsonFragment(['id' => $id]);
        Carbon::setTestNow($approvedAt->copy()->addDays(2)->addMinute());
        $this->asMember($viewer)->getJson('/api/v1/home/stories')->assertOk()->assertJsonMissing(['id' => $id]);
        $this->getJson("/api/v1/home/stories/{$id}")->assertNotFound();
        $this->artisan('website:prune-expired-stories')->assertSuccessful();
        $this->assertNull(Story::withTrashed()->find($id));
    }

    public function test_pending_story_is_missing_from_the_website_home_payload(): void
    {
        $owner = $this->member('girl');
        $viewer = $this->member('boy');
        $id = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)->assertCreated()->json('data.id');

        $this->asMember($viewer)->getJson('/api/v1/home')->assertOk()->assertJsonPath('stories', []);
        $this->approveStory($id);
        $this->getJson('/api/v1/home')->assertOk()->assertJsonPath('stories.0.id', $id);
    }

    public function test_the_mobile_api_hides_pending_stories_and_exposes_the_new_fields(): void
    {
        $owner = $this->member('girl');
        $viewer = $this->member('boy');
        $id = $this->asMember($owner)->post('/api/mobile/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)
            ->assertCreated()->assertJsonPath('moderation_status', 'pending')->assertJsonPath('data.approved_at', null)
            ->assertJsonPath('data.rejection_reason', null)->json('data.id');

        $this->asMember($viewer)->getJson('/api/mobile/v1/home/stories')->assertOk()->assertJsonMissing(['id' => $id]);
        $this->asMember($owner)->getJson('/api/mobile/v1/home/stories/mine')->assertOk()->assertJsonPath('data.0.status', 'pending');
    }

    public function test_rejection_reason_reaches_only_the_owner_and_the_story_never_goes_public(): void
    {
        $owner = $this->member('girl');
        $viewer = $this->member('boy');
        $id = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)->assertCreated()->json('data.id');

        $this->rejectAsAdmin($id, 'Face is not visible')->assertRedirect();

        $this->asMember($owner)->getJson('/api/v1/home/stories/mine')->assertOk()
            ->assertJsonPath('data.0.status', 'rejected')->assertJsonPath('data.0.rejection_reason', 'Face is not visible');
        $this->getJson("/api/v1/home/stories/{$id}")->assertOk()->assertJsonPath('data.rejection_reason', 'Face is not visible');
        $this->assertHiddenFrom($viewer, $id);

        $notice = UserNotification::query()->where('user_id', $owner->id)->where('type', 'story.rejected')->sole();
        $this->assertSame('Your story was not approved. Reason: Face is not visible', $notice->message);
        $this->assertSame(0, UserNotification::query()->where('user_id', $viewer->id)->count());
    }

    public function test_approval_notifies_the_owner(): void
    {
        $owner = $this->member('boy');
        $id = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)->assertCreated()->json('data.id');

        $this->approveAsAdmin($id);

        $this->assertSame('Story approved', UserNotification::query()->where('user_id', $owner->id)->where('type', 'story.approved')->sole()->title);
    }

    public function test_a_decided_story_cannot_be_decided_again(): void
    {
        $owner = $this->member('girl');
        $rejected = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)->json('data.id');
        $approved = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('b.jpg')], self::JSON)->json('data.id');
        $this->rejectAsAdmin($rejected, 'No');
        $this->approveAsAdmin($approved);

        $this->approveAsAdmin($rejected)->assertSessionHasErrors('status');
        $this->assertSame('rejected', Story::query()->findOrFail($rejected)->status);
        $this->rejectAsAdmin($approved, 'Too late')->assertSessionHasErrors('status');
        $this->assertSame('approved', Story::query()->findOrFail($approved)->status);
    }

    public function test_a_story_whose_media_file_is_missing_cannot_be_approved(): void
    {
        $owner = $this->member('girl');
        $id = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)->json('data.id');
        Storage::disk('local')->delete(Story::query()->findOrFail($id)->media_path);

        $this->approveAsAdmin($id)->assertSessionHasErrors('status');

        $story = Story::query()->findOrFail($id);
        $this->assertSame('pending', $story->status);
        $this->assertNull($story->expires_at);
    }

    public function test_approving_and_rejecting_need_their_own_permissions(): void
    {
        $owner = $this->member('girl');
        $id = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)->json('data.id');

        $viewOnly = $this->adminWith(['stories.view']);
        $this->actingAsAdmin($viewOnly)->patch("/admin/stories/{$id}/status", ['status' => 'approved', 'reason' => 'ok'])->assertForbidden();
        $this->patch("/admin/stories/{$id}/status", ['status' => 'rejected', 'reason' => 'no'])->assertForbidden();
        $this->assertSame('pending', Story::query()->findOrFail($id)->status);

        $approver = $this->adminWith(['stories.view', 'stories.approve']);
        $this->actingAsAdmin($approver)->patch("/admin/stories/{$id}/status", ['status' => 'rejected', 'reason' => 'no'])->assertForbidden();
        $this->patch("/admin/stories/{$id}/status", ['status' => 'approved', 'reason' => 'ok'])->assertRedirect();
        $this->assertSame('approved', Story::query()->findOrFail($id)->status);
    }

    public function test_pending_stories_count_against_the_daily_limit_and_deleting_one_gives_the_slot_back(): void
    {
        StorySetting::current()->forceFill(['daily_submission_limit' => 1])->save();
        $owner = $this->member('girl');

        $id = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)->assertCreated()->json('data.id');
        $this->getJson('/api/v1/home/stories/settings')->assertOk()->assertJsonPath('submissions_remaining_today', 0);
        $this->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('b.jpg')], self::JSON)->assertStatus(429);

        $this->deleteJson("/api/v1/home/stories/{$id}")->assertOk();
        $this->assertNull(Story::withTrashed()->find($id));
        $this->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('c.jpg')], self::JSON)->assertCreated();
    }

    public function test_upload_tells_only_the_owner_and_approval_tells_the_audience(): void
    {
        $owner = $this->member('girl');
        Event::fake([MemberPageUpdated::class]);

        $id = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)->assertCreated()->json('data.id');
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->userId === $owner->id && in_array('stories', $e->resources, true));
        Event::assertNotDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->audienceRole === 'boy');

        $this->approveAsAdmin($id);
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->userId === 0 && $e->audienceRole === 'boy' && in_array('stories', $e->resources, true));
    }

    public function test_admin_sidebar_counts_pending_stories_only_for_story_reviewers(): void
    {
        $owner = $this->member('girl');
        $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON);
        $this->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('b.jpg')], self::JSON);
        $this->approveStory(Story::query()->orderBy('id')->firstOrFail());

        $this->actingAsAdmin($this->adminWith(['stories.view', 'stories.approve']))->get('/admin/stories')->assertOk()
            ->assertInertia(fn ($page) => $page->where('navigationCounts.pendingStories', 1));
        $this->actingAsAdmin($this->adminWith(['stories.view', 'dashboard.view']))->get('/admin/stories')->assertOk()
            ->assertInertia(fn ($page) => $page->where('navigationCounts.pendingStories', null));
    }

    public function test_the_pending_queue_lists_the_oldest_story_first_by_default(): void
    {
        $owner = $this->member('girl');
        $newer = $this->storyRow($owner, ['status' => 'pending', 'approved_at' => null, 'published_at' => null, 'expires_at' => null, 'created_at' => now()->subHour()]);
        $older = $this->storyRow($owner, ['status' => 'pending', 'approved_at' => null, 'published_at' => null, 'expires_at' => null, 'created_at' => now()->subDay()]);

        $this->actingAsAdmin($this->adminWith(['stories.view']))->get('/admin/stories?status=pending')->assertOk()
            ->assertInertia(fn ($page) => $page->where('stories.data.0.id', $older->id)->where('stories.data.1.id', $newer->id));
        $this->get('/admin/stories?status=pending&direction=desc')->assertOk()
            ->assertInertia(fn ($page) => $page->where('stories.data.0.id', $newer->id));
    }

    public function test_the_story_page_gives_reviewers_the_lifetime_to_apply(): void
    {
        $owner = $this->member('girl');
        $id = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)->json('data.id');

        $this->actingAsAdmin($this->adminWith(['stories.view']))->get("/admin/stories/{$id}")->assertOk()
            ->assertInertia(fn ($page) => $page->where('story.status', 'pending')->where('story.lifetimeDays', 2));
    }

    public function test_unreviewed_pending_stories_are_auto_rejected_after_the_configured_days(): void
    {
        $owner = $this->member('girl');
        $stale = $this->storyRow($owner, ['status' => 'pending', 'approved_at' => null, 'published_at' => null, 'expires_at' => null, 'created_at' => now()->subDays(8)]);
        $fresh = $this->storyRow($owner, ['status' => 'pending', 'approved_at' => null, 'published_at' => null, 'expires_at' => null, 'created_at' => now()->subDays(6)]);

        $this->artisan('website:prune-expired-stories')->assertSuccessful();

        $stale->refresh();
        $this->assertSame('rejected', $stale->status);
        $this->assertSame('Not reviewed within 7 days', $stale->rejection_reason);
        $this->assertNull($stale->expires_at);
        $this->assertSame('pending', $fresh->fresh()->status);
        $this->assertDatabaseHas('story_status_histories', [
            'story_id' => $stale->id, 'admin_user_id' => null, 'from_status' => 'pending', 'to_status' => 'rejected', 'reason' => 'Not reviewed within 7 days',
        ]);
        $this->assertSame(
            'Your story was not approved. Reason: Not reviewed within 7 days',
            UserNotification::query()->where('user_id', $owner->id)->where('type', 'story.rejected')->sole()->message,
        );
        $this->asMember($owner)->getJson('/api/v1/home/stories/mine')->assertOk()->assertJsonFragment(['rejection_reason' => 'Not reviewed within 7 days']);

        // Running it again does nothing more.
        $this->artisan('website:prune-expired-stories')->assertSuccessful();
        $this->assertSame(1, StoryStatusHistory::query()->where('story_id', $stale->id)->count());
    }

    public function test_auto_reject_can_be_switched_off(): void
    {
        config(['stories.pending_max_age_days' => 0]);
        $story = $this->storyRow($this->member('girl'), ['status' => 'pending', 'approved_at' => null, 'published_at' => null, 'expires_at' => null, 'created_at' => now()->subDays(60)]);

        $this->artisan('website:prune-expired-stories')->assertSuccessful();

        $this->assertSame('pending', $story->fresh()->status);
    }

    public function test_rejected_stories_are_purged_after_the_retention_period_but_the_audit_record_stays(): void
    {
        $owner = $this->member('girl');
        $old = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)->json('data.id');
        $recent = $this->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('b.jpg')], self::JSON)->json('data.id');
        $this->rejectAsAdmin($old, 'Not suitable');
        $this->rejectAsAdmin($recent, 'Not suitable');
        $oldPath = Story::query()->findOrFail($old)->media_path;
        $recentPath = Story::query()->findOrFail($recent)->media_path;
        StoryStatusHistory::query()->where('story_id', $old)->update(['created_at' => now()->subDays(31)]);
        StoryStatusHistory::query()->where('story_id', $recent)->update(['created_at' => now()->subDays(29)]);

        $this->artisan('website:prune-expired-stories')->assertSuccessful();

        $this->assertNull(Story::withTrashed()->find($old));
        Storage::disk('local')->assertMissing($oldPath);
        $this->assertSame(0, StoryStatusHistory::query()->where('story_id', $old)->count());
        $this->assertNotNull(Story::query()->find($recent));
        Storage::disk('local')->assertExists($recentPath);
        $this->assertTrue(AdminAuditLog::query()->where('action', 'stories.rejected')->where('subject_id', $old)->exists());
    }

    public function test_rejected_stories_are_kept_when_retention_is_zero(): void
    {
        config(['stories.rejected_retention_days' => 0]);
        $story = $this->storyRow($this->member('girl'), ['status' => 'rejected', 'rejection_reason' => 'x', 'approved_at' => null, 'published_at' => null, 'expires_at' => null]);
        $story->forceFill(['updated_at' => now()->subDays(400)])->save();

        $this->artisan('website:prune-expired-stories')->assertSuccessful();

        $this->assertNotNull(Story::query()->find($story->id));
    }

    public function test_stories_that_were_already_live_keep_running_to_their_own_expiry(): void
    {
        $owner = $this->member('girl');
        $viewer = $this->member('boy');
        $live = $this->storyRow($owner, ['expires_at' => now()->addHours(3)]);

        $this->artisan('website:prune-expired-stories')->assertSuccessful();

        $this->asMember($viewer)->getJson('/api/v1/home/stories')->assertOk()->assertJsonFragment(['id' => $live->id]);
    }

    #[DataProvider('directions')]
    public function test_pending_and_rejected_stories_refuse_reactions_comments_replies_and_reports_from_the_audience(string $ownerType, string $viewerType): void
    {
        $owner = $this->member($ownerType);
        $viewer = $this->member($viewerType);
        $pending = $this->storyRow($owner, ['status' => 'pending', 'approved_at' => null, 'published_at' => null, 'expires_at' => null]);
        $rejected = $this->storyRow($owner, ['status' => 'rejected', 'rejection_reason' => 'No', 'approved_at' => null, 'published_at' => null, 'expires_at' => null]);

        foreach ([$pending, $rejected] as $story) {
            $commentId = DB::table('story_comments')->insertGetId(['story_id' => $story->id, 'user_id' => $owner->id, 'body' => 'x', 'created_at' => now(), 'updated_at' => now()]);
            $this->asMember($viewer);
            $this->putJson("/api/v1/home/stories/{$story->id}/reaction", ['reaction' => '❤️', 'active' => true])->assertNotFound();
            $this->getJson("/api/v1/home/stories/{$story->id}/comments")->assertNotFound();
            $this->getJson("/api/v1/home/stories/{$story->id}/comments/{$commentId}/replies")->assertNotFound();
            $this->postJson("/api/v1/home/stories/{$story->id}/comments/{$commentId}/replies", ['body' => 'Hey'])->assertNotFound();
            $this->postJson("/api/v1/home/stories/{$story->id}/reports", ['category' => 'spam'])->assertNotFound();
            $this->assertHiddenFrom($viewer, $story->id);
        }
        $this->assertSame(0, DB::table('story_reactions')->count());
        $this->assertSame(0, DB::table('story_reports')->count());
    }

    public function test_the_story_vanishes_from_feed_and_home_exactly_at_the_expiry_instant_and_the_expired_event_never_fires_for_undecided_stories(): void
    {
        $owner = $this->member('girl');
        $viewer = $this->member('boy');
        $at = Carbon::parse('2026-12-01 10:00:00', 'UTC');
        Carbon::setTestNow($at);
        $id = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)->json('data.id');
        $pending = $this->storyRow($owner, ['status' => 'pending', 'approved_at' => null, 'published_at' => null, 'expires_at' => null, 'created_at' => $at->copy()->subDays(3)]);
        $rejected = $this->storyRow($owner, ['status' => 'rejected', 'rejection_reason' => 'No', 'approved_at' => null, 'published_at' => null, 'expires_at' => null]);
        $this->approveAsAdmin($id);
        $expiresAt = Story::query()->findOrFail($id)->expires_at->copy();

        Carbon::setTestNow($expiresAt->copy()->subSecond());
        $this->asMember($viewer)->getJson('/api/v1/home/stories')->assertJsonFragment(['id' => $id]);
        $this->getJson('/api/v1/home')->assertJsonPath('stories.0.id', $id);

        Carbon::setTestNow($expiresAt);
        $this->asMember($viewer)->getJson('/api/v1/home/stories')->assertOk()->assertJsonMissing(['id' => $id]);
        $this->getJson('/api/v1/home')->assertOk()->assertJsonPath('stories', []);
        $this->get("/api/v1/home/stories/{$id}/media")->assertNotFound();

        Event::fake([StoryExpired::class]);
        $this->artisan('website:prune-expired-stories')->assertSuccessful();
        Event::assertDispatchedTimes(StoryExpired::class, 1);
        Event::assertDispatched(StoryExpired::class, fn (StoryExpired $e): bool => $e->story->id === $id);
        $this->assertNotNull(Story::query()->find($rejected->id));
        $this->assertSame('pending', $pending->fresh()->status);
    }

    public function test_auto_reject_leaves_approved_and_already_rejected_stories_alone(): void
    {
        $owner = $this->member('boy');
        $approved = $this->storyRow($owner, ['expires_at' => now()->addDay(), 'created_at' => now()->subDays(20)]);
        $rejected = $this->storyRow($owner, ['status' => 'rejected', 'rejection_reason' => 'Manual reason', 'approved_at' => null, 'published_at' => null, 'expires_at' => null, 'created_at' => now()->subDays(20)]);

        $this->artisan('website:prune-expired-stories')->assertSuccessful();

        $this->assertSame('approved', $approved->fresh()->status);
        $this->assertSame('Manual reason', $rejected->fresh()->rejection_reason);
        $this->assertSame(0, StoryStatusHistory::query()->whereIn('story_id', [$approved->id, $rejected->id])->where('admin_user_id', null)->count());
        $this->assertSame(0, UserNotification::query()->where('user_id', $owner->id)->where('type', 'story.rejected')->count());
    }

    public function test_auto_rejected_stories_are_purged_after_the_retention_window_counted_from_the_auto_rejection(): void
    {
        $owner = $this->member('girl');
        $story = $this->storyRow($owner, ['status' => 'pending', 'approved_at' => null, 'published_at' => null, 'expires_at' => null, 'created_at' => now()->subDays(40)]);
        $path = $story->media_path;

        $this->artisan('website:prune-expired-stories')->assertSuccessful();
        // Rejected just now: far older upload, but retention counts from rejection.
        $this->assertSame('rejected', $story->fresh()->status);
        Storage::disk('local')->assertExists($path);

        Carbon::setTestNow(now()->addDays(31));
        $this->artisan('website:prune-expired-stories')->assertSuccessful();
        $this->assertNull(Story::withTrashed()->find($story->id));
        Storage::disk('local')->assertMissing($path);
    }

    public function test_a_legacy_rejected_row_without_history_still_purges(): void
    {
        $owner = $this->member('girl');
        $legacy = $this->storyRow($owner, ['status' => 'rejected', 'rejection_reason' => 'x', 'approved_at' => null, 'published_at' => null, 'expires_at' => null]);
        $legacy->forceFill(['updated_at' => now()->subDays(45)])->save();

        $this->artisan('website:prune-expired-stories')->assertSuccessful();

        $this->assertNull(Story::withTrashed()->find($legacy->id));
    }

    public function test_a_story_rejected_then_removed_by_hand_is_never_exposed(): void
    {
        $owner = $this->member('girl');
        $viewer = $this->member('boy');
        $id = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)->json('data.id');
        $this->rejectAsAdmin($id, 'No');

        $this->actingAsAdmin($this->adminWith(['stories.view', 'stories.remove']))
            ->patch("/admin/stories/{$id}/status", ['status' => 'removed', 'reason' => 'Gone'])->assertSessionHasErrors('status');
        $this->assertHiddenFrom($viewer, $id);
    }

    public function test_a_pending_story_removed_by_an_admin_stays_invisible_and_loses_its_media(): void
    {
        $owner = $this->member('girl');
        $viewer = $this->member('boy');
        $id = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)->json('data.id');
        $path = Story::query()->findOrFail($id)->media_path;

        $this->actingAsAdmin($this->adminWith(['stories.view', 'stories.remove']))
            ->patch("/admin/stories/{$id}/status", ['status' => 'removed', 'reason' => 'Policy'])->assertRedirect();

        $this->assertSame('removed', Story::query()->findOrFail($id)->status);
        Storage::disk('local')->assertMissing($path);
        $this->assertHiddenFrom($viewer, $id);
        $this->asMember($owner)->getJson("/api/v1/home/stories/{$id}")->assertNotFound();
    }

    public function test_a_story_hidden_while_pending_stays_hidden_after_approval(): void
    {
        $owner = $this->member('girl');
        $viewer = $this->member('boy');
        $id = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)->json('data.id');
        Story::query()->whereKey($id)->update(['hidden_at' => now()]);

        $this->approveAsAdmin($id)->assertRedirect();

        $this->assertSame('approved', Story::query()->findOrFail($id)->status);
        $this->assertHiddenFrom($viewer, $id);
    }

    public function test_the_owner_cannot_count_a_view_react_or_comment_on_their_own_pending_story(): void
    {
        $owner = $this->member('boy');
        $id = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)->json('data.id');

        $this->postJson("/api/v1/home/stories/{$id}/view")->assertNotFound();
        $this->putJson("/api/v1/home/stories/{$id}/reaction", ['reaction' => '❤️', 'active' => true])->assertNotFound();
        $this->postJson("/api/v1/home/stories/{$id}/comments", ['body' => 'Hi'])->assertNotFound();
        $this->assertSame(0, DB::table('story_views')->count());
    }

    public function test_the_following_filter_never_returns_a_pending_story(): void
    {
        $girl = $this->member('girl');
        $boy = $this->member('boy');
        UserInteraction::query()->create(['user_id' => $boy->id, 'target_user_id' => $girl->id, 'type' => 'like']);
        $id = $this->asMember($girl)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)->json('data.id');

        $this->asMember($boy)->getJson('/api/v1/home/stories?filter=following')->assertOk()->assertJsonMissing(['id' => $id]);
        $this->approveStory($id);
        $this->getJson('/api/v1/home/stories?filter=following')->assertOk()->assertJsonFragment(['id' => $id]);
    }

    public function test_mobile_upload_broadcast_is_owner_only(): void
    {
        $owner = $this->member('boy');
        Event::fake([MemberPageUpdated::class]);

        $this->asMember($owner)->post('/api/mobile/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)->assertCreated();

        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->userId === $owner->id);
        Event::assertNotDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->audienceRole !== null);
    }

    public function test_home_orders_stories_by_when_they_went_live_not_when_they_were_uploaded(): void
    {
        $owner = $this->member('girl');
        $viewer = $this->member('boy');
        $recent = $this->storyRow($owner, ['published_at' => now()->subHours(2), 'approved_at' => now()->subHours(2), 'created_at' => now()->subHours(3)]);
        $oldUpload = $this->storyRow($owner, ['status' => 'pending', 'approved_at' => null, 'published_at' => null, 'expires_at' => null, 'created_at' => now()->subDays(5)]);
        $this->approveStory($oldUpload);

        $this->asMember($viewer)->getJson('/api/v1/home')->assertOk()
            ->assertJsonPath('stories.0.id', $oldUpload->id)->assertJsonPath('stories.1.id', $recent->id);
    }

    public function test_a_long_rejection_reason_is_shortened_in_the_notice_but_kept_whole_on_the_story(): void
    {
        $owner = $this->member('girl');
        $id = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)->json('data.id');
        $reason = str_repeat('a', 1000);

        $this->rejectAsAdmin($id, $reason)->assertRedirect();

        $message = UserNotification::query()->where('user_id', $owner->id)->where('type', 'story.rejected')->sole()->message;
        $this->assertLessThanOrEqual(500, mb_strlen($message));
        $this->assertStringEndsWith('…', $message);
        $this->getJson('/api/v1/home/stories/mine')->assertOk()->assertJsonPath('data.0.rejection_reason', $reason);
    }

    public function test_auto_rejection_leaves_an_audit_record_that_outlives_the_purge(): void
    {
        $story = $this->storyRow($this->member('girl'), ['status' => 'pending', 'approved_at' => null, 'published_at' => null, 'expires_at' => null, 'created_at' => now()->subDays(8)]);

        $this->artisan('website:prune-expired-stories')->assertSuccessful();
        $this->assertTrue(AdminAuditLog::query()->where('action', 'stories.auto_rejected')->where('subject_id', (string) $story->id)->whereNull('admin_user_id')->exists());

        Carbon::setTestNow(now()->addDays(31));
        $this->artisan('website:prune-expired-stories')->assertSuccessful();
        $this->assertNull(Story::withTrashed()->find($story->id));
        $this->assertTrue(AdminAuditLog::query()->where('action', 'stories.auto_rejected')->where('subject_id', (string) $story->id)->exists());
    }

    public function test_a_story_hidden_by_an_admin_is_still_purged_after_rejection_retention(): void
    {
        $story = $this->storyRow($this->member('girl'), ['status' => 'pending', 'approved_at' => null, 'published_at' => null, 'expires_at' => null, 'hidden_at' => now()]);
        $this->rejectAsAdmin($story->id, 'No');
        StoryStatusHistory::query()->where('story_id', $story->id)->update(['created_at' => now()->subDays(31)]);

        $this->artisan('website:prune-expired-stories')->assertSuccessful();

        $this->assertNull(Story::withTrashed()->find($story->id));
    }

    public function test_a_reason_written_before_the_cutover_stays_private_but_a_new_one_is_shown(): void
    {
        $owner = $this->member('girl');
        $old = $this->storyRow($owner, ['status' => 'rejected', 'rejection_reason' => 'Internal note', 'approved_at' => null, 'published_at' => null, 'expires_at' => null]);
        StoryStatusHistory::query()->create(['story_id' => $old->id, 'admin_user_id' => null, 'from_status' => 'pending', 'to_status' => 'rejected', 'reason' => 'Internal note']);
        StoryStatusHistory::query()->where('story_id', $old->id)->update(['created_at' => Carbon::parse('2026-12-01', 'UTC')]);
        $new = $this->storyRow($owner, ['status' => 'pending', 'approved_at' => null, 'published_at' => null, 'expires_at' => null]);
        $this->rejectAsAdmin($new->id, 'Shown to you');

        $rows = collect($this->asMember($owner)->getJson('/api/v1/home/stories/mine')->assertOk()->json('data'))->keyBy('id');
        $this->assertNull($rows[$old->id]['rejection_reason']);
        $this->assertSame('Shown to you', $rows[$new->id]['rejection_reason']);
        $this->getJson("/api/v1/home/stories/{$old->id}")->assertOk()->assertJsonPath('data.rejection_reason', null);
    }

    public function test_an_approval_needs_no_reason_but_rejecting_and_removing_do(): void
    {
        $owner = $this->member('girl');
        $a = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)->json('data.id');
        $b = $this->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('b.jpg')], self::JSON)->json('data.id');
        $admin = $this->adminWith(['stories.view', 'stories.approve', 'stories.reject', 'stories.remove']);

        $this->actingAsAdmin($admin)->patch("/admin/stories/{$b}/status", ['status' => 'rejected'])->assertSessionHasErrors('reason');
        $this->patch("/admin/stories/{$b}/status", ['status' => 'removed', 'reason' => ''])->assertSessionHasErrors('reason');
        $this->assertSame('pending', Story::query()->findOrFail($b)->status);
        $this->patch("/admin/stories/{$a}/status", ['status' => 'approved'])->assertSessionDoesntHaveErrors()->assertRedirect();
        $this->assertSame('approved', Story::query()->findOrFail($a)->status);
        $this->assertNotSame('', (string) StoryStatusHistory::query()->where('story_id', $a)->value('reason'));
    }

    public function test_reject_auto_reject_and_purge_work_for_a_boy_owner_too(): void
    {
        $boy = $this->member('boy');
        $rejected = $this->asMember($boy)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)->json('data.id');
        $stale = $this->storyRow($boy, ['status' => 'pending', 'approved_at' => null, 'published_at' => null, 'expires_at' => null, 'created_at' => now()->subDays(8)]);

        $this->rejectAsAdmin($rejected, 'Not suitable');
        $this->artisan('website:prune-expired-stories')->assertSuccessful();

        $this->assertSame('rejected', $stale->fresh()->status);
        $this->assertSame(2, UserNotification::query()->where('user_id', $boy->id)->where('type', 'story.rejected')->count());
        StoryStatusHistory::query()->whereIn('story_id', [$rejected, $stale->id])->update(['created_at' => now()->subDays(31)]);
        $this->artisan('website:prune-expired-stories')->assertSuccessful();
        $this->assertSame(0, Story::query()->where('user_id', $boy->id)->count());
    }

    // ---------------------------------------------------------------- helpers

    private function assertHiddenFrom(User $viewer, int $id): void
    {
        $this->asMember($viewer)->getJson('/api/v1/home/stories')->assertOk()->assertJsonMissing(['id' => $id]);
        $this->getJson('/api/v1/home')->assertOk()->assertJsonPath('stories', []);
        $this->getJson("/api/v1/home/stories/{$id}")->assertNotFound();
        $this->get("/api/v1/home/stories/{$id}/media")->assertNotFound();
        $this->postJson("/api/v1/home/stories/{$id}/view")->assertNotFound();
        $this->postJson("/api/v1/home/stories/{$id}/comments", ['body' => 'Hello'])->assertNotFound();
    }

    private function approveAsAdmin(int $id): TestResponse
    {
        return $this->actingAsAdmin($this->adminWith(['stories.view', 'stories.approve', 'stories.reject']))
            ->patch("/admin/stories/{$id}/status", ['status' => 'approved', 'reason' => 'Looks fine']);
    }

    private function rejectAsAdmin(int $id, string $reason): TestResponse
    {
        return $this->actingAsAdmin($this->adminWith(['stories.view', 'stories.approve', 'stories.reject']))
            ->patch("/admin/stories/{$id}/status", ['status' => 'rejected', 'reason' => $reason]);
    }

    /** Sanctum caches the resolved user per app instance; reset so one test can act as several members. */
    private function asMember(User $user): static
    {
        Auth::forgetGuards();

        return $this->actingAs($user, 'web');
    }

    /** @param list<string> $permissions */
    private function adminWith(array $permissions): AdminUser
    {
        $slug = 'custom-'.md5(implode(',', $permissions));
        $role = AdminRole::query()->where('slug', $slug)->first() ?? AdminRole::query()->create(['name' => $slug, 'slug' => $slug, 'is_system' => false]);
        $role->permissions()->sync(AdminPermission::query()->whereIn('slug', $permissions)->pluck('id')->all());
        $admin = AdminUser::query()->where('email', $slug.'@story-approval.example.test')->first() ?? AdminUser::query()->create([
            'name' => 'Story Reviewer',
            'email' => $slug.'@story-approval.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->syncWithoutDetaching([$role->id]);

        return $admin->fresh();
    }

    private function storyRow(User $owner, array $overrides = []): Story
    {
        $path = UploadedFile::fake()->image('story.jpg')->store('website/stories', 'local');
        $createdAt = $overrides['created_at'] ?? null;
        unset($overrides['created_at']);
        $story = Story::query()->create(array_merge([
            'user_id' => $owner->id,
            'media_type' => 'image',
            'media_path' => $path,
            'status' => 'approved',
            'approved_at' => now()->subHour(),
            'published_at' => now()->subHour(),
            'expires_at' => now()->addDay(),
        ], $overrides));
        if ($createdAt !== null) {
            $story->forceFill(['created_at' => $createdAt])->save();
        }

        return $story;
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
}
