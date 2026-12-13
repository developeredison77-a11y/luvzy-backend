<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\StoryApproved;
use App\Events\StorySubmitted;
use App\Models\AdminAuditLog;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\HostCallPlan;
use App\Models\Interest;
use App\Models\Story;
use App\Models\StoryComment;
use App\Models\StoryReport;
use App\Models\StorySetting;
use App\Models\StoryStatusHistory;
use App\Models\User;
use App\Models\UserInteraction;
use App\Services\Stories\PhpUploadLimits;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class StoryInstantPublishAndAdminVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private const JSON = ['Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(AdminAccessSeeder::class);
        // Deterministic regardless of the php.ini of the machine running the suite.
        $this->fakePhpLimits(null, null);
    }

    // ---------------------------------------------------------------- uploads wait for admin approval

    /** @return array<string, array{bool}> */
    public static function reviewSettings(): array
    {
        return ['review required on' => [true], 'review required off' => [false]];
    }

    #[DataProvider('reviewSettings')]
    public function test_member_story_waits_for_approval_whatever_the_review_setting(bool $reviewRequired): void
    {
        Event::fake([StorySubmitted::class, StoryApproved::class]);
        StorySetting::current()->forceFill(['media_review_required' => $reviewRequired, 'expiration_days' => 3])->save();
        $owner = $this->member('girl');
        $viewer = $this->member('boy');

        $response = $this->asMember($owner)->post('/api/v1/home/stories', [
            'media' => UploadedFile::fake()->image('moment.jpg'),
            'caption' => 'Waiting for review',
        ], self::JSON)->assertCreated()
            ->assertJsonPath('moderation_status', 'pending')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.approved_at', null)
            ->assertJsonPath('data.published_at', null)
            ->assertJsonPath('data.expires_at', null);

        $story = Story::query()->findOrFail($response->json('data.id'));
        $this->assertSame('pending', $story->status);
        $this->assertNull($story->approved_by);
        $this->assertNull($story->approved_at);
        $this->assertNull($story->published_at);
        $this->assertNull($story->expires_at);
        Storage::disk('local')->assertExists($story->media_path);
        $this->assertDatabaseMissing('story_status_histories', ['story_id' => $story->id]);
        Event::assertDispatched(StorySubmitted::class);
        Event::assertNotDispatched(StoryApproved::class);

        $this->asMember($viewer)->getJson('/api/v1/home/stories')->assertOk()->assertJsonMissing(['id' => $story->id]);
        $this->get(route('api.website.home.story-media', ['story' => $story->id]))->assertNotFound();
    }

    public function test_member_without_birth_date_or_city_can_post_and_watch_stories(): void
    {
        // Registration records the 18+ confirmation and leaves date of birth and city blank.
        $boy = User::factory()->create(['status' => 'active', 'is_verified' => true]);
        $boy->profile()->create(['account_type' => 'boy']);
        $girl = User::factory()->acceptedHostTerms()->create(['status' => 'active', 'is_verified' => true]);
        $girl->profile()->create(['account_type' => 'girl']);

        $this->asMember($boy)->getJson('/api/v1/home/stories/settings')->assertOk()->assertJsonPath('eligible', true);
        $story = $this->asMember($girl)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('moment.jpg')], self::JSON)
            ->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->approveStory($story);

        $this->asMember($boy)->getJson('/api/v1/home/stories')->assertOk()->assertJsonFragment(['id' => $story]);
        $this->asMember($boy)->postJson("/api/v1/home/stories/{$story}/view")->assertOk();
    }

    public function test_member_with_a_saved_birth_date_under_18_cannot_use_stories_and_their_stories_stay_hidden(): void
    {
        $message = 'Stories are only available to members aged 18 or over.';
        $minor = User::factory()->create(['status' => 'active', 'is_verified' => true]);
        $minor->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(17)->toDateString()]);

        $this->asMember($minor)->getJson('/api/v1/home/stories/settings')->assertOk()->assertJsonPath('eligible', false);
        $this->asMember($minor)->getJson('/api/v1/home/stories')->assertForbidden()->assertJsonPath('message', $message);
        $this->asMember($minor)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('moment.jpg')], self::JSON)
            ->assertForbidden()->assertJsonPath('message', $message);
        $this->assertSame(0, Story::query()->count());

        // A story saved before the birth date was set under 18 is no longer shown to anyone else.
        $owner = $this->member('girl');
        $viewer = $this->member('boy');
        $story = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('moment.jpg')], self::JSON)
            ->assertCreated()->json('data.id');
        $this->approveStory($story);
        $comment = $this->asMember($viewer)->postJson("/api/v1/home/stories/{$story}/comments", ['body' => 'Lovely'])->assertCreated()->json('data.id');
        $owner->profile->forceFill(['date_of_birth' => now()->subYears(16)->toDateString()])->save();
        $this->asMember($viewer)->getJson('/api/v1/home/stories')->assertOk()->assertJsonMissing(['id' => $story]);
        $this->asMember($viewer)->postJson("/api/v1/home/stories/{$story}/view")->assertNotFound();

        // The under-18 owner keeps their own story but cannot read or answer adults' comments on it.
        $owner = $owner->fresh();
        $this->asMember($owner)->getJson('/api/v1/home/stories/mine')->assertOk()->assertJsonFragment(['id' => $story]);
        $this->asMember($owner)->getJson("/api/v1/home/stories/{$story}/comments")->assertNotFound();
        $this->asMember($owner)->postJson("/api/v1/home/stories/{$story}/comments/{$comment}/replies", ['body' => 'Hi'])->assertNotFound();
        $this->asMember($owner)->postJson("/api/v1/home/stories/{$story}/comments", ['body' => 'Hi'])->assertNotFound();
        $this->assertSame(1, StoryComment::query()->where('story_id', $story)->count());
    }

    public function test_profile_photo_review_setting_still_holds_profile_photos_for_review(): void
    {
        $member = $this->member('girl');

        StorySetting::current()->forceFill(['media_review_required' => true])->save();
        $this->asMember($member)->post('/api/v1/home/profile/photo', ['profile_image' => UploadedFile::fake()->image('me.jpg', 600, 600)], self::JSON)
            ->assertStatus(202)->assertJsonPath('status', 'pending');
        $this->assertNull($member->fresh()->profile_image_path);

        $other = $this->member('girl');
        StorySetting::current()->forceFill(['media_review_required' => false])->save();
        $this->asMember($other)->post('/api/v1/home/profile/photo', ['profile_image' => UploadedFile::fake()->image('me.jpg', 600, 600)], self::JSON)
            ->assertOk()->assertJsonPath('status', 'approved');
        $this->assertNotNull($other->fresh()->profile_image_path);
    }

    // ---------------------------------------------------------------- upload limits

    public function test_php_limit_values_are_parsed_from_ini_shorthand(): void
    {
        $php = new PhpUploadLimits;

        $this->assertSame(2 * 1024 * 1024, $php->parse('2M'));
        $this->assertSame(8 * 1024 * 1024, $php->parse('8m'));
        $this->assertSame(1024 ** 3, $php->parse('1G'));
        $this->assertSame(512 * 1024, $php->parse('512K'));
        $this->assertSame(1024, $php->parse('1024'));
        $this->assertNull($php->parse('0'));
        $this->assertNull($php->parse('-1'));
        $this->assertNull($php->parse(''));
        $this->assertNull($php->parse(false));
    }

    public function test_settings_endpoint_reports_effective_limits_capped_by_php(): void
    {
        $member = $this->member('girl');
        $this->asMember($member);

        // Configured: image 10 MB (10240 KB), video 40 MB (40960 KB), 60 s.
        $this->fakePhpLimits(null, null);
        $this->getJson('/api/v1/home/stories/settings')->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('max_image_bytes', 10240 * 1024)
            ->assertJsonPath('max_video_bytes', 40960 * 1024)
            ->assertJsonPath('max_video_seconds', 60);

        // PHP upload_max_filesize 2M, post_max_size 8M (the default php.ini): the video limit collapses to 2 MB.
        $this->fakePhpLimits(2 * 1024 * 1024, 8 * 1024 * 1024);
        $this->getJson('/api/v1/home/stories/settings')->assertOk()
            ->assertJsonPath('max_image_bytes', 2 * 1024 * 1024)
            ->assertJsonPath('max_video_bytes', 2 * 1024 * 1024);

        // post_max_size is tighter than both configured caps: request size minus the 64 KB headroom.
        $this->fakePhpLimits(1024 ** 3, 8 * 1024 * 1024);
        $this->getJson('/api/v1/home/stories/settings')->assertOk()
            ->assertJsonPath('max_image_bytes', 8 * 1024 * 1024 - 64 * 1024)
            ->assertJsonPath('max_video_bytes', 8 * 1024 * 1024 - 64 * 1024);

        // Generous PHP limits leave the configured values untouched.
        $this->fakePhpLimits(1024 ** 3, 1024 ** 3);
        $this->getJson('/api/v1/home/stories/settings')->assertOk()
            ->assertJsonPath('max_image_bytes', 10240 * 1024)
            ->assertJsonPath('max_video_bytes', 40960 * 1024);
    }

    public function test_upload_validation_names_the_real_limit(): void
    {
        $this->fakePhpLimits(2 * 1024 * 1024, 8 * 1024 * 1024);
        $member = $this->member('girl');

        $response = $this->asMember($member)->post('/api/v1/home/stories', [
            'media' => UploadedFile::fake()->create('clip.mp4', 3000, 'video/mp4'),
        ], self::JSON)->assertUnprocessable()->assertJsonValidationErrors('media');

        $this->assertStringContainsString('2 MB', $response->json('errors.media.0'));
        $this->assertDatabaseCount('stories', 0);
    }

    public function test_php_rejected_upload_gets_a_clear_size_message_instead_of_required(): void
    {
        $this->fakePhpLimits(2 * 1024 * 1024, 8 * 1024 * 1024);
        $member = $this->member('girl');
        // What PHP hands over when the file exceeds upload_max_filesize: an error code and no temp file.
        $failed = new UploadedFile('', 'clip.mp4', 'video/mp4', UPLOAD_ERR_INI_SIZE, true);

        $response = $this->asMember($member)->post('/api/v1/home/stories', ['media' => $failed], self::JSON)
            ->assertUnprocessable()->assertJsonValidationErrors('media');

        $message = $response->json('errors.media.0');
        $this->assertStringContainsString('too large', $message);
        $this->assertStringContainsString('2 MB', $message);
        $this->assertStringNotContainsString('required', $message);
    }

    public function test_request_above_post_max_size_returns_json_413_for_api_routes(): void
    {
        $limit = (new PhpUploadLimits)->postMaxSizeBytes();
        if ($limit === null) {
            $this->markTestSkipped('post_max_size is unlimited in this PHP configuration.');
        }
        $server = ['CONTENT_LENGTH' => $limit + 1024, 'CONTENT_TYPE' => 'multipart/form-data; boundary=x'];

        $this->call('POST', '/api/v1/home/stories', [], [], [], $server)
            ->assertStatus(413)
            ->assertJsonPath('message', 'This file is too large to upload.');

        $web = $this->call('POST', '/admin/login', [], [], [], $server);
        $web->assertStatus(413);
        $this->assertStringNotContainsString('json', (string) $web->headers->get('Content-Type'));
    }

    // ---------------------------------------------------------------- hide / show

    public function test_hidden_story_leaves_every_member_surface_but_stays_with_its_owner(): void
    {
        [$owner, $viewer, $story] = $this->liveStory();
        $comment = StoryComment::query()->create(['story_id' => $story->id, 'user_id' => $owner->id, 'body' => 'First']);
        $admin = $this->loginAdmin('content-moderator');

        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => true, 'reason' => 'Needs another look'])->assertRedirect();

        $fresh = $story->fresh();
        $this->assertNotNull($fresh->hidden_at);
        $this->assertSame($admin->id, $fresh->hidden_by);
        $this->assertSame('approved', $fresh->status);
        Storage::disk('local')->assertExists($fresh->media_path);

        $this->asMember($viewer)->getJson('/api/v1/home/stories')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/home')->assertOk()->assertJsonCount(0, 'stories');
        $this->getJson("/api/v1/home/stories/{$story->id}")->assertNotFound();
        $this->get(route('api.website.home.story-media', ['story' => $story->id]))->assertNotFound();
        $this->postJson("/api/v1/home/stories/{$story->id}/view")->assertNotFound();
        $this->putJson("/api/v1/home/stories/{$story->id}/reaction", ['reaction' => '❤️', 'active' => true])->assertNotFound();
        $this->getJson("/api/v1/home/stories/{$story->id}/comments")->assertNotFound();
        $this->postJson("/api/v1/home/stories/{$story->id}/comments", ['body' => 'Hello'])->assertNotFound();
        $this->getJson("/api/v1/home/stories/{$story->id}/comments/{$comment->id}/replies")->assertNotFound();
        $this->postJson("/api/v1/home/stories/{$story->id}/comments/{$comment->id}/replies", ['body' => 'Hi'])->assertNotFound();
        $this->postJson("/api/v1/home/stories/{$story->id}/reports", ['category' => 'spam'])->assertNotFound();
        $this->assertDatabaseCount('story_reports', 0);

        // The owner still sees it, flagged hidden, and cannot interact with it as if it were public.
        $this->asMember($owner)->getJson('/api/v1/home/stories/mine')->assertOk()
            ->assertJsonPath('data.0.id', $story->id)
            ->assertJsonPath('data.0.status', 'hidden');
        $this->getJson('/api/v1/home/stories')->assertOk()->assertJsonCount(0, 'data');
        $this->putJson("/api/v1/home/stories/{$story->id}/reaction", ['reaction' => '❤️', 'active' => true])->assertNotFound();
        $this->getJson("/api/v1/home/stories/{$story->id}/comments")->assertNotFound();
    }

    public function test_showing_a_hidden_story_makes_it_visible_again_and_both_actions_are_audited_idempotently(): void
    {
        [$owner, $viewer, $story] = $this->liveStory();
        $admin = $this->loginAdmin('content-moderator');

        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => true])->assertRedirect();
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => true])->assertRedirect();
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'stories.hidden')->count());

        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => false, 'reason' => 'Reviewed, fine'])->assertRedirect();
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => false])->assertRedirect();

        $fresh = $story->fresh();
        $this->assertNull($fresh->hidden_at);
        $this->assertNull($fresh->hidden_by);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'stories.shown')->count());
        $log = AdminAuditLog::query()->where('action', 'stories.shown')->firstOrFail();
        $this->assertSame($admin->id, $log->admin_user_id);
        $this->assertSame(Story::class, $log->subject_type);
        $this->assertSame((string) $story->id, $log->subject_id);
        $this->assertSame('Reviewed, fine', $log->reason);

        $this->asMember($viewer)->getJson('/api/v1/home/stories')->assertOk()->assertJsonFragment(['id' => $story->id]);
        $this->getJson("/api/v1/home/stories/{$story->id}")->assertOk();
        $this->get(route('api.website.home.story-media', ['story' => $story->id]))->assertOk();
        $this->asMember($owner)->getJson('/api/v1/home/stories/mine')->assertJsonPath('data.0.status', 'approved');
    }

    public function test_visibility_input_is_validated_and_removed_stories_cannot_be_toggled(): void
    {
        [, , $story] = $this->liveStory();
        $this->loginAdmin('content-moderator');

        $this->patch("/admin/stories/{$story->id}/visibility", [])->assertSessionHasErrors('hidden');
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => 'maybe'])->assertSessionHasErrors('hidden');
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => true, 'reason' => str_repeat('x', 1001)])->assertSessionHasErrors('reason');

        $story->forceFill(['status' => 'removed'])->save();
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => true])->assertSessionHasErrors('hidden');
        $this->assertNull($story->fresh()->hidden_at);
    }

    // ---------------------------------------------------------------- soft delete

    public function test_admin_deleted_story_is_purged_with_its_media_but_the_audit_record_stays(): void
    {
        [$owner, $viewer, $story] = $this->liveStory();
        $path = $story->media_path;
        $admin = $this->loginAdmin('content-moderator');

        $this->delete("/admin/stories/{$story->id}", ['reason' => 'Violates the community guidelines'])->assertRedirect();

        $this->assertNull(Story::withTrashed()->find($story->id));
        Storage::disk('local')->assertMissing($path);
        $log = AdminAuditLog::query()->where('action', 'stories.deleted')->firstOrFail();
        $this->assertSame($admin->id, $log->admin_user_id);
        $this->assertSame('Violates the community guidelines', $log->reason);
        $this->assertSame((string) $story->id, $log->subject_id);

        $this->asMember($viewer)->getJson('/api/v1/home/stories')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/home')->assertOk()->assertJsonCount(0, 'stories');
        $this->getJson("/api/v1/home/stories/{$story->id}")->assertNotFound();
        $this->get(route('api.website.home.story-media', ['story' => $story->id]))->assertNotFound();
        $this->postJson("/api/v1/home/stories/{$story->id}/reports", ['category' => 'spam'])->assertNotFound();

        $this->asMember($owner)->getJson('/api/v1/home/stories/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/home/stories/{$story->id}")->assertNotFound();
        $this->get(route('api.website.home.story-media', ['story' => $story->id]))->assertNotFound();
        $this->deleteJson("/api/v1/home/stories/{$story->id}")->assertNotFound();

        // Deleting again is a 404, not a second audit row.
        $this->delete("/admin/stories/{$story->id}", ['reason' => 'Violates the community guidelines'])->assertNotFound();
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'stories.deleted')->count());
    }

    public function test_admin_delete_removes_a_reported_story_and_everything_linked_to_it(): void
    {
        [, $viewer, $story] = $this->liveStory();
        $story->forceFill(['hidden_at' => now()])->save();
        $report = StoryReport::query()->create(['story_id' => $story->id, 'reporter_user_id' => $viewer->id, 'category' => 'spam', 'status' => 'open', 'priority' => 'normal']);
        DB::table('story_report_status_histories')->insert(['story_report_id' => $report->id, 'admin_user_id' => null, 'from_status' => 'open', 'to_status' => 'open', 'reason' => 'x', 'created_at' => now()]);
        StoryStatusHistory::query()->create(['story_id' => $story->id, 'admin_user_id' => null, 'from_status' => 'approved', 'to_status' => 'approved', 'reason' => 'x']);
        $comment = StoryComment::query()->create(['story_id' => $story->id, 'user_id' => $viewer->id, 'body' => 'hi']);
        StoryComment::query()->create(['story_id' => $story->id, 'user_id' => $viewer->id, 'parent_id' => $comment->id, 'body' => 'reply']);
        DB::table('story_views')->insert(['story_id' => $story->id, 'user_id' => $viewer->id, 'viewed_at' => now()]);
        DB::table('story_reactions')->insert(['story_id' => $story->id, 'user_id' => $viewer->id, 'reaction' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $this->loginAdmin('content-moderator');

        $this->from("https://other-host.example/admin/stories/{$story->id}")->delete("/admin/stories/{$story->id}", ['reason' => 'Violates the community guidelines'])
            ->assertRedirect(route('admin.stories.index'))->assertSessionHas('success', 'Story deleted permanently.');

        $this->assertNull(Story::withTrashed()->find($story->id));
        Storage::disk('local')->assertMissing($story->media_path);
        foreach (['story_reports', 'story_report_status_histories', 'story_status_histories', 'story_comments', 'story_views', 'story_reactions'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
        $audit = AdminAuditLog::query()->where('action', 'stories.deleted')->firstOrFail();
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'stories.deleted')->count());
        $before = $audit->before_values;
        $this->assertSame(1, $before['reports']);
        $this->assertTrue($before['hidden']);
        $this->assertSame('approved', $before['status']);
        $this->assertSame($story->user_id, $before['user_id']);
        $this->assertSame('image', $before['media_type']);
        $this->assertArrayHasKey('caption', $before);
        $this->assertArrayHasKey('created_at', $before);
    }

    public function test_admin_delete_from_the_list_goes_back_to_the_list(): void
    {
        [, , $story] = $this->liveStory();
        $this->loginAdmin('content-moderator');

        $this->from('/admin/stories?page=2')->delete("/admin/stories/{$story->id}", ['reason' => 'Violates the community guidelines'])
            ->assertRedirect('/admin/stories?page=2');
    }

    public function test_soft_delete_requires_a_reason(): void
    {
        [, , $story] = $this->liveStory();
        $this->loginAdmin('content-moderator');

        $this->delete("/admin/stories/{$story->id}", [])->assertSessionHasErrors('reason');
        $this->delete("/admin/stories/{$story->id}", ['reason' => ''])->assertSessionHasErrors('reason');
        $this->assertNotSoftDeleted('stories', ['id' => $story->id]);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'stories.deleted')->count());
    }

    public function test_prune_purges_legacy_soft_deleted_stories_and_still_sweeps_real_orphans(): void
    {
        [, , $story] = $this->liveStory();
        $story->delete();
        $orphan = 'website/stories/orphan.jpg';
        Storage::disk('local')->put($orphan, 'orphan');
        $old = time() - 3 * 86400;
        touch(Storage::disk('local')->path($orphan), $old);
        touch(Storage::disk('local')->path($story->media_path), $old);

        $this->artisan('website:prune-expired-stories')->assertSuccessful();

        Storage::disk('local')->assertMissing($story->media_path);
        Storage::disk('local')->assertMissing($orphan);
        $this->assertNull(Story::withTrashed()->find($story->id));
    }

    // ---------------------------------------------------------------- admin permissions

    public function test_hide_and_delete_require_the_stories_remove_permission(): void
    {
        [, , $story] = $this->liveStory();
        $this->loginAdminWith(['dashboard.view', 'stories.view']);

        $this->get('/admin/stories')->assertOk();
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => true])->assertForbidden();
        $this->delete("/admin/stories/{$story->id}", ['reason' => 'Violates the community guidelines'])->assertForbidden();

        $fresh = Story::withTrashed()->findOrFail($story->id);
        $this->assertNull($fresh->hidden_at);
        $this->assertNull($fresh->deleted_at);
        $this->assertSame(0, AdminAuditLog::query()->whereIn('action', ['stories.hidden', 'stories.deleted'])->count());
    }

    public function test_hide_and_delete_are_forbidden_without_stories_view_and_for_guests(): void
    {
        [, , $story] = $this->liveStory();

        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => true])->assertRedirect();
        $this->delete("/admin/stories/{$story->id}", ['reason' => 'Violates the community guidelines'])->assertRedirect();

        $this->loginAdmin('operations-admin');
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => true])->assertForbidden();
        $this->delete("/admin/stories/{$story->id}", ['reason' => 'Violates the community guidelines'])->assertForbidden();
        $this->assertNull($story->fresh()->hidden_at);
        $this->assertNotSoftDeleted('stories', ['id' => $story->id]);
    }

    // ---------------------------------------------------------------- admin listing

    public function test_admin_index_lists_every_story_by_default_and_filters_visibility_and_deleted(): void
    {
        $owner = $this->member('girl');
        $old = $this->storyRow($owner, ['created_at' => now()->subDays(45)]);
        $recent = $this->storyRow($owner);
        $hidden = $this->storyRow($owner, ['hidden_at' => now()]);
        $deleted = $this->storyRow($owner);
        $deleted->delete();
        $this->loginAdmin('content-moderator');

        $ids = fn ($page) => collect($page->toArray()['props']['stories']['data'])->pluck('id')->sort()->values()->all();

        $this->get('/admin/stories')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/Stories/Index')
            ->where('stories.total', 3)
            ->where('analytics.summaryScope', 'all')
            ->where('analytics.summary.totalStories', 3)
            ->where('analytics.summary.hiddenStories', 1)
            ->where('analytics.summary.deletedStories', 1)
            ->where('can.remove', true)
            ->where('stories.data', fn ($rows) => collect($rows)->pluck('id')->contains($old->id)));

        $this->get('/admin/stories?visibility=hidden')->assertInertia(fn ($page) => $page
            ->where('stories.total', 1)->where('stories.data.0.id', $hidden->id)->where('stories.data.0.hidden', true)->where('stories.data.0.deleted', false));
        $this->get('/admin/stories?visibility=visible')->assertInertia(fn ($page) => $page
            ->where('stories.total', 2)->where('stories.data', fn ($rows) => ! collect($rows)->pluck('id')->contains($hidden->id)));
        $this->get('/admin/stories?visibility=all')->assertInertia(fn ($page) => $page->where('stories.total', 3));
        $this->get('/admin/stories?deleted=only')->assertInertia(fn ($page) => $page
            ->where('stories.total', 1)->where('stories.data.0.id', $deleted->id)->where('stories.data.0.deleted', true));
        $this->get('/admin/stories?deleted=without')->assertInertia(fn ($page) => $page->where('stories.total', 3));
        $this->get('/admin/stories?from='.now()->subDays(20)->toDateString())->assertInertia(fn ($page) => $page
            ->where('analytics.summaryScope', 'range')
            ->where('stories.total', 2)
            ->where('stories.data', fn ($rows) => ! collect($rows)->pluck('id')->contains($old->id) && collect($rows)->pluck('id')->contains($recent->id)));
        $this->get('/admin/stories?visibility=bogus')->assertSessionHasErrors('visibility');
        $this->get('/admin/stories?deleted=maybe')->assertSessionHasErrors('deleted');
    }

    public function test_admin_can_still_open_and_preview_a_legacy_soft_deleted_story(): void
    {
        [, , $story] = $this->liveStory();
        $admin = $this->loginAdmin('content-moderator');
        // A legacy row soft-deleted before deletes became permanent (the prune command purges these).
        $story->forceFill(['deleted_by' => $admin->id])->save();
        $story->delete();

        $this->get("/admin/stories/{$story->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/Stories/Show')
            ->where('story.id', $story->id)
            ->where('story.deleted', true)
            ->where('story.deletedBy', 'Story Admin')
            ->where('can.remove', true));
        $this->get("/admin/stories/{$story->id}/media")->assertOk();

        // The moderation endpoints do not act on a deleted story.
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => true])->assertNotFound();
    }

    public function test_story_report_pages_still_render_when_the_story_is_a_legacy_soft_deleted_row(): void
    {
        [$owner, $viewer, $story] = $this->liveStory();
        $report = StoryReport::query()->create([
            'story_id' => $story->id, 'reporter_user_id' => $viewer->id, 'category' => 'spam', 'status' => 'open', 'priority' => 'normal',
        ]);
        $this->loginAdmin('content-moderator');
        $story->delete();

        $this->get('/admin/story-reports')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/StoryReports/Index')
            ->where('reports.total', 1)
            ->where('reports.data.0.storyId', $story->id));
        $this->get("/admin/story-reports/{$report->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/StoryReports/Show')
            ->where('report.storyId', $story->id)
            ->where('report.reportedUserId', $owner->id)
            ->where('report.reportedUserName', $owner->name)
            ->where('report.storyStatus', 'approved'));
        $this->patch("/admin/story-reports/{$report->id}/status", ['status' => 'dismissed', 'reason' => 'Story was already deleted'])->assertRedirect();
        $this->assertSame('dismissed', $report->fresh()->status);
    }

    public function test_dashboard_counts_deleted_stories_in_created_total_but_not_as_live(): void
    {
        $owner = $this->member('girl');
        $this->storyRow($owner, ['status' => 'approved'])->delete();
        $this->storyRow($owner, ['status' => 'approved']);
        $this->storyRow($owner, ['status' => 'approved', 'hidden_at' => now()]);
        $this->storyRow($owner, ['status' => 'approved', 'expires_at' => now()->subHour()]);
        $this->loginAdmin('content-moderator');

        $this->get('/admin/dashboard')->assertOk()->assertInertia(fn ($page) => $page
            ->where('metrics.stories.active', 1)
            ->where('metrics.stories.expired', 1)
            ->where('metrics.stories.createdInPeriod', 4));
    }

    // ---------------------------------------------------------------- favorites

    public function test_favorites_include_the_numeric_user_id_and_the_profile_can_be_opened(): void
    {
        $viewer = $this->member('boy');
        $girl = $this->member('girl');
        $girl->forceFill(['presence_status' => 'online', 'last_seen_at' => now()])->save();
        UserInteraction::query()->create(['user_id' => $viewer->id, 'target_user_id' => $girl->id, 'type' => 'like']);

        $response = $this->asMember($viewer)->getJson('/api/v1/home/favorites')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $girl->id);
        $this->assertNotEmpty($response->json('data.0.profile_key'));

        $this->getJson('/api/v1/home/profiles/'.$response->json('data.0.id'))->assertOk()
            ->assertJsonPath('data.id', $girl->id)
            ->assertJsonPath('liked', true);

        // A girl viewer sees liked boys and boys she showed interest in, each with an id.
        $girlViewer = $this->member('girl');
        $liked = $this->member('boy');
        $interested = $this->member('boy');
        UserInteraction::query()->create(['user_id' => $girlViewer->id, 'target_user_id' => $liked->id, 'type' => 'like']);
        Interest::query()->create(['user_id' => $girlViewer->id, 'target_user_id' => $interested->id]);
        $ids = collect($this->asMember($girlViewer)->getJson('/api/v1/home/favorites')->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        $this->assertSame(collect([$liked->id, $interested->id])->sort()->values()->all(), $ids);
    }

    public function test_favorites_keep_ineligible_members_listed_with_a_null_id_and_only_open_profiles_carry_an_id(): void
    {
        $viewer = $this->member('boy');
        $eligible = $this->member('girl');
        $noCity = $this->member('girl');
        $noCity->profile->forceFill(['city' => '   '])->save();
        $underage = $this->member('girl');
        $underage->profile->forceFill(['date_of_birth' => now()->subYears(17)->toDateString()])->save();
        $inactive = $this->member('girl');
        $inactive->forceFill(['status' => 'suspended'])->save();
        $unverified = $this->member('girl');
        $unverified->forceFill(['is_verified' => false])->save();
        $blocked = $this->member('girl');
        $blockedMe = $this->member('girl');
        $everyone = [$eligible, $noCity, $underage, $inactive, $unverified, $blocked, $blockedMe];
        foreach ($everyone as $girl) {
            $girl->forceFill(['presence_status' => 'online', 'last_seen_at' => now()])->save();
            UserInteraction::query()->create(['user_id' => $viewer->id, 'target_user_id' => $girl->id, 'type' => 'like']);
        }
        UserInteraction::query()->create(['user_id' => $viewer->id, 'target_user_id' => $blocked->id, 'type' => 'block']);
        UserInteraction::query()->create(['user_id' => $blockedMe->id, 'target_user_id' => $viewer->id, 'type' => 'block']);

        // Previous listing rules: active + verified + adult counterpart, never blocked either way. The member with
        // an unusable city stays in the list but cannot be opened, so it has no id.
        $listed = collect($this->asMember($viewer)->getJson('/api/v1/home/favorites')->assertOk()->assertJsonCount(2, 'data')->json('data'))
            ->keyBy('name');
        $this->assertSame($eligible->id, $listed[$eligible->name]['id']);
        $this->assertTrue($listed[$eligible->name]['can_open']);
        $this->assertNull($listed[$noCity->name]['id']);
        $this->assertFalse($listed[$noCity->name]['can_open']);
        $this->assertNotEmpty($listed[$noCity->name]['profile_key']);
        $this->getJson('/api/v1/home/profiles/'.$eligible->id)->assertOk();
        $this->getJson('/api/v1/home/profiles/'.$noCity->id)->assertNotFound();

        // Girl viewer: a boy without a usable city cannot be opened. A missing birth date is allowed
        // because adulthood was confirmed at registration.
        $girlViewer = $this->member('girl');
        $okBoy = $this->member('boy');
        $cityless = $this->member('boy');
        $cityless->profile->forceFill(['city' => null])->save();
        $noDob = $this->member('boy');
        $noDob->profile->forceFill(['date_of_birth' => null])->save();
        foreach ([$okBoy, $cityless, $noDob] as $boy) {
            Interest::query()->create(['user_id' => $girlViewer->id, 'target_user_id' => $boy->id]);
        }
        $listed = collect($this->asMember($girlViewer)->getJson('/api/v1/home/favorites')->assertOk()->assertJsonCount(3, 'data')->json('data'))
            ->keyBy('name');
        $this->assertSame($okBoy->id, $listed[$okBoy->name]['id']);
        $this->assertNull($listed[$cityless->name]['id']);
        $this->assertSame($noDob->id, $listed[$noDob->name]['id']);
        $this->assertSame([true, false, true], [$listed[$okBoy->name]['can_open'], $listed[$cityless->name]['can_open'], $listed[$noDob->name]['can_open']]);
        $this->getJson('/api/v1/home/profiles/'.$okBoy->id)->assertOk();

        // A viewer's city is optional. Missing it does not hide otherwise eligible favorites.
        $girlViewer->profile->forceFill(['city' => null])->save();
        $unopenable = $this->asMember($girlViewer)->getJson('/api/v1/home/favorites')->assertOk()->assertJsonCount(3, 'data')->json('data');
        $this->assertSame([$okBoy->id, null, $noDob->id], collect($unopenable)->pluck('id')->all());
        $this->assertSame([true, false, true], collect($unopenable)->pluck('can_open')->all());
    }

    public function test_favorites_query_count_does_not_grow_with_the_number_of_paid_host_favorites(): void
    {
        $this->seed(HostCallPlanSeeder::class);
        $planId = HostCallPlan::query()->where('slug', 'friendly')->value('id');
        $countQueries = function (int $hosts) use ($planId): int {
            $viewer = $this->member('boy');
            foreach (range(1, $hosts) as $ignored) {
                $girl = $this->member('girl');
                $girl->forceFill(['presence_status' => 'online', 'last_seen_at' => now(), 'is_paid_host' => true, 'host_call_plan_id' => $planId])->save();
                UserInteraction::query()->create(['user_id' => $viewer->id, 'target_user_id' => $girl->id, 'type' => 'like']);
            }
            $this->asMember($viewer);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/v1/home/favorites')->assertOk()->assertJsonCount($hosts, 'data')->assertJsonPath('data.0.can_open', true);
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        $this->assertNotNull($planId);
        $this->assertSame($countQueries(2), $countQueries(7));
    }

    public function test_blocked_members_cannot_open_each_others_profile_or_photos_in_either_direction(): void
    {
        $viewer = $this->member('boy');
        $girl = $this->member('girl');
        $photo = UploadedFile::fake()->image('girl.jpg')->store('user-profile-images/'.$girl->id, 'local');
        $viewerPhoto = UploadedFile::fake()->image('boy.jpg')->store('user-profile-images/'.$viewer->id, 'local');
        $girl->forceFill(['presence_status' => 'online', 'last_seen_at' => now(), 'profile_image_path' => $photo, 'video_call_enabled' => true])->save();
        $viewer->forceFill(['profile_image_path' => $viewerPhoto])->save();
        UserInteraction::query()->create(['user_id' => $viewer->id, 'target_user_id' => $girl->id, 'type' => 'like']);

        $key = $this->asMember($viewer)->getJson('/api/v1/home/favorites')->assertOk()->json('data.0.profile_key');
        $urls = [
            'profile' => "/api/v1/home/profiles/{$girl->id}",
            'photo' => "/api/v1/home/profiles/{$girl->id}/photo",
            'active-profile photo' => "/api/v1/home/active-profiles/{$key}/photo",
            'random-call photo' => "/api/v1/home/random-call-profiles/{$key}/photo?mode=video",
        ];
        $assertAll = function (int $status) use ($urls): void {
            foreach ($urls as $label => $url) {
                $this->assertSame($status, $this->get($url, self::JSON)->getStatusCode(), "{$label} should answer {$status}");
            }
        };

        // Not blocked: everything opens.
        $assertAll(200);

        // The viewer blocked her.
        $block = UserInteraction::query()->create(['user_id' => $viewer->id, 'target_user_id' => $girl->id, 'type' => 'block']);
        $assertAll(404);
        $this->get("/api/v1/home/profiles/{$viewer->id}/photo")->assertOk(); // own photo keeps working

        // Unblocked again.
        $block->delete();
        $assertAll(200);

        // She blocked the viewer.
        UserInteraction::query()->create(['user_id' => $girl->id, 'target_user_id' => $viewer->id, 'type' => 'block']);
        $assertAll(404);

        // The blocker's own photo is still served to her.
        $this->asMember($girl)->get("/api/v1/home/profiles/{$girl->id}/photo")->assertOk();
    }

    public function test_a_block_between_other_members_does_not_hide_a_story_from_an_unrelated_viewer(): void
    {
        [$owner, $viewer, $story] = $this->liveStory();
        $stranger = $this->member('girl');
        // Someone else blocked the viewer, and the owner blocked someone else: neither involves the pair.
        UserInteraction::query()->create(['user_id' => $stranger->id, 'target_user_id' => $viewer->id, 'type' => 'block']);
        UserInteraction::query()->create(['user_id' => $owner->id, 'target_user_id' => $stranger->id, 'type' => 'block']);

        $this->asMember($viewer)->getJson("/api/v1/home/stories/{$story->id}")->assertOk();

        UserInteraction::query()->create(['user_id' => $owner->id, 'target_user_id' => $viewer->id, 'type' => 'block']);
        $this->getJson("/api/v1/home/stories/{$story->id}")->assertNotFound();
    }

    // ---------------------------------------------------------------- helpers

    /** Sanctum caches the resolved user per app instance; reset so one test can act as several members. */
    private function asMember(User $user): static
    {
        Auth::forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function fakePhpLimits(?int $upload, ?int $post): void
    {
        $this->app->instance(PhpUploadLimits::class, new class($upload, $post) extends PhpUploadLimits
        {
            public function __construct(private readonly ?int $upload, private readonly ?int $post) {}

            public function uploadMaxFilesizeBytes(): ?int
            {
                return $this->upload;
            }

            public function postMaxSizeBytes(): ?int
            {
                return $this->post;
            }
        });
    }

    /** @return array{User, User, Story} owner, viewer, a published story */
    private function liveStory(): array
    {
        $owner = $this->member('girl');
        $viewer = $this->member('boy');

        return [$owner, $viewer, $this->storyRow($owner)];
    }

    private function storyRow(User $owner, array $overrides = []): Story
    {
        $path = UploadedFile::fake()->image('story.jpg')->store('website/stories', 'local');
        $createdAt = $overrides['created_at'] ?? null;
        unset($overrides['created_at']);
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
        if ($createdAt !== null || $hiddenAt !== null) {
            $story->forceFill(array_filter(['created_at' => $createdAt, 'hidden_at' => $hiddenAt]))->save();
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

    private function loginAdmin(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Story Admin',
            'email' => $roleSlug.'@story-visibility.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }

    /** @param list<string> $permissions */
    private function loginAdminWith(array $permissions): AdminUser
    {
        $role = AdminRole::query()->create(['name' => 'Custom', 'slug' => 'custom-'.md5(implode(',', $permissions)), 'is_system' => false]);
        $role->permissions()->sync(AdminPermission::query()->whereIn('slug', $permissions)->pluck('id')->all());
        $admin = AdminUser::query()->create([
            'name' => 'Story Viewer',
            'email' => 'custom@story-visibility.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach($role->id);
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
