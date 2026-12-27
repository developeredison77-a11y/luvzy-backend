<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\Story;
use App\Models\StoryComment;
use App\Models\StoryReport;
use App\Models\StorySetting;
use App\Models\User;
use App\Models\UserInteraction;
use App\Services\Stories\PhpUploadLimits;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Independent adversarial coverage for instant story publishing, admin hide/delete, upload hardening,
 * favorites eligibility and block handling.
 */
final class QaStoriesVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private const JSON = ['Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(AdminAccessSeeder::class);
        $this->fakePhpLimits(null, null);
    }

    // ------------------------------------------------------------ hidden story, endpoint by endpoint

    /** @return array<string, array{string, string, array<string, mixed>}> */
    public static function memberEndpoints(): array
    {
        return [
            'show' => ['GET', 'stories/{s}', []],
            'media' => ['GET', 'stories/{s}/media', []],
            'view' => ['POST', 'stories/{s}/view', []],
            'reaction' => ['PUT', 'stories/{s}/reaction', ['reaction' => '❤️', 'active' => true]],
            'list comments' => ['GET', 'stories/{s}/comments', []],
            'create comment' => ['POST', 'stories/{s}/comments', ['body' => 'hello']],
            'list replies' => ['GET', 'stories/{s}/comments/{c}/replies', []],
            'create reply' => ['POST', 'stories/{s}/comments/{c}/replies', ['body' => 'hi']],
            'report' => ['POST', 'stories/{s}/reports', ['category' => 'spam']],
        ];
    }

    #[DataProvider('memberEndpoints')]
    public function test_hidden_story_is_404_for_a_non_owner_on_every_endpoint(string $method, string $path, array $body): void
    {
        [$owner, $viewer, $story] = $this->liveStory();
        $comment = StoryComment::query()->create(['story_id' => $story->id, 'user_id' => $owner->id, 'body' => 'First']);
        $this->hide($story);

        $url = '/api/v1/home/'.str_replace(['{s}', '{c}'], [$story->id, $comment->id], $path);
        $this->asMember($viewer)->json($method, $url, $body)->assertNotFound();
        $this->assertDatabaseCount('story_reports', 0);
        $this->assertSame(1, StoryComment::query()->count());
        $this->assertSame(0, DB::table('story_reactions')->count());
    }

    /** @return array<string, array{string, string, array<string, mixed>}> */
    public static function ownerInteractionEndpoints(): array
    {
        return [
            'reaction' => ['PUT', 'stories/{s}/reaction', ['reaction' => '❤️', 'active' => true]],
            'list comments' => ['GET', 'stories/{s}/comments', []],
            'create comment' => ['POST', 'stories/{s}/comments', ['body' => 'sneaky']],
            'list replies' => ['GET', 'stories/{s}/comments/{c}/replies', []],
            'create reply' => ['POST', 'stories/{s}/comments/{c}/replies', ['body' => 'sneaky']],
        ];
    }

    #[DataProvider('ownerInteractionEndpoints')]
    public function test_owner_cannot_bypass_hiding_through_social_endpoints(string $method, string $path, array $body): void
    {
        [$owner, $viewer, $story] = $this->liveStory();
        $comment = StoryComment::query()->create(['story_id' => $story->id, 'user_id' => $viewer->id, 'body' => 'Nice']);
        $this->hide($story);

        $url = '/api/v1/home/'.str_replace(['{s}', '{c}'], [$story->id, $comment->id], $path);
        $this->asMember($owner)->json($method, $url, $body)->assertNotFound();
        $this->assertSame(1, StoryComment::query()->count());
        $this->assertSame(0, DB::table('story_reactions')->count());
    }

    public function test_owner_may_still_open_a_hidden_story_but_nobody_gets_media_after_a_soft_delete(): void
    {
        [$owner, $viewer, $story] = $this->liveStory();
        $this->hide($story);
        $this->asMember($owner)->getJson("/api/v1/home/stories/{$story->id}")->assertOk()->assertJsonPath('data.status', 'hidden');

        $story->delete();
        foreach ([$owner, $viewer] as $member) {
            $this->asMember($member);
            $this->getJson("/api/v1/home/stories/{$story->id}")->assertNotFound();
            $this->get(route('api.website.home.story-media', ['story' => $story->id]))->assertNotFound();
            $this->getJson("/api/v1/home/stories/{$story->id}/comments")->assertNotFound();
        }
    }

    public function test_hiding_then_soft_deleting_then_touching_the_trashed_story_is_handled_cleanly(): void
    {
        [, , $story] = $this->liveStory();
        $this->loginAdmin('content-moderator');

        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => true, 'reason' => 'Look again'])->assertRedirect();
        $this->delete("/admin/stories/{$story->id}", ['reason' => 'Clear policy violation'])->assertRedirect();

        // The story is gone for good: its detail page and media are 404 for admins too.
        $this->get("/admin/stories/{$story->id}")->assertNotFound();
        $this->get("/admin/stories/{$story->id}/media")->assertNotFound();
        // Mutations on a deleted story are 404, never 500, and write no audit rows.
        $before = AdminAuditLog::query()->count();
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => false])->assertNotFound();
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => true])->assertNotFound();
        $this->patch("/admin/stories/{$story->id}/status", ['status' => 'approved', 'reason' => 'Restore please'])->assertNotFound();
        $this->delete("/admin/stories/{$story->id}", ['reason' => 'Clear policy violation'])->assertNotFound();
        $this->assertSame($before, AdminAuditLog::query()->count());

        $this->assertNull(Story::withTrashed()->find($story->id));
    }

    public function test_double_delete_writes_one_audit_row_and_the_second_is_not_found(): void
    {
        [, , $story] = $this->liveStory();
        $this->loginAdmin('content-moderator');
        $this->delete("/admin/stories/{$story->id}", ['reason' => 'First removal reason'])->assertRedirect();
        $this->delete("/admin/stories/{$story->id}", ['reason' => 'Second removal reason'])->assertNotFound();

        $this->assertSame(1, AdminAuditLog::query()->where('action', 'stories.deleted')->count());
        $this->assertNull(Story::withTrashed()->find($story->id));
    }

    // ------------------------------------------------------------ delete reason validation

    /** @return array<string, array{mixed, bool}> */
    public static function reasons(): array
    {
        return [
            'missing' => [null, false],
            'empty' => ['', false],
            'blank spaces' => ['          ', false],
            '9 chars' => ['123456789', true],
            '10 chars' => ['1234567890', true],
            '1000 chars' => [str_repeat('a', 1000), true],
            '1001 chars' => [str_repeat('a', 1001), false],
            'array' => [['a', 'b'], false],
        ];
    }

    #[DataProvider('reasons')]
    public function test_delete_reason_boundaries(mixed $reason, bool $accepted): void
    {
        [, , $story] = $this->liveStory();
        $this->loginAdmin('content-moderator');

        $response = $this->from('/admin/stories')->delete("/admin/stories/{$story->id}", $reason === null ? [] : ['reason' => $reason]);

        if ($accepted) {
            $response->assertRedirect();
            $response->assertSessionHasNoErrors();
            $this->assertNull(Story::withTrashed()->find($story->id));
            $this->assertSame(1, AdminAuditLog::query()->where('action', 'stories.deleted')->count());
        } else {
            $response->assertSessionHasErrors('reason');
            $this->assertNotSoftDeleted('stories', ['id' => $story->id]);
            $this->assertSame(0, AdminAuditLog::query()->where('action', 'stories.deleted')->count());
        }
    }

    public function test_visibility_input_is_strictly_validated(): void
    {
        [, , $story] = $this->liveStory();
        $this->loginAdmin('content-moderator');

        $this->patch("/admin/stories/{$story->id}/visibility", [])->assertSessionHasErrors('hidden');
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => 'maybe'])->assertSessionHasErrors('hidden');
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => true, 'reason' => str_repeat('x', 1001)])->assertSessionHasErrors('reason');
        $this->assertNull($story->fresh()->hidden_at);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'stories.hidden')->count());
    }

    // ------------------------------------------------------------ permissions and audit

    public function test_admin_without_stories_remove_is_forbidden_on_all_mutations_but_can_read(): void
    {
        [$owner, $viewer, $story] = $this->liveStory();
        $comment = StoryComment::query()->create(['story_id' => $story->id, 'user_id' => $viewer->id, 'body' => 'x']);
        $this->loginAdminWith(['dashboard.view', 'stories.view']);

        $this->get('/admin/stories')->assertOk();
        $this->get("/admin/stories/{$story->id}")->assertOk();
        $this->get("/admin/stories/{$story->id}/media")->assertOk();
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => true])->assertForbidden();
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => false])->assertForbidden();
        $this->delete("/admin/stories/{$story->id}", ['reason' => 'Clear policy violation'])->assertForbidden();
        $this->delete("/admin/stories/{$story->id}/comments/{$comment->id}", ['reason' => 'Clear policy violation'])->assertForbidden();

        $this->assertNull($story->fresh()->hidden_at);
        $this->assertNotSoftDeleted('stories', ['id' => $story->id]);
        $this->assertNotSoftDeleted('story_comments', ['id' => $comment->id]);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'like', 'stories.%')->count());
    }

    public function test_remove_permission_without_view_is_still_forbidden(): void
    {
        [, , $story] = $this->liveStory();
        $this->loginAdminWith(['dashboard.view', 'stories.remove']);

        $this->get('/admin/stories')->assertForbidden();
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => true])->assertForbidden();
        $this->delete("/admin/stories/{$story->id}", ['reason' => 'Clear policy violation'])->assertForbidden();
        $this->assertNull($story->fresh()->hidden_at);
    }

    public function test_audit_rows_capture_actor_subject_and_reason_for_hide_show_delete(): void
    {
        [, , $story] = $this->liveStory();
        $admin = $this->loginAdmin('content-moderator');

        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => true, 'reason' => 'Check later'])->assertRedirect();
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => true, 'reason' => 'Repeat'])->assertRedirect();
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => false])->assertRedirect();
        $this->delete("/admin/stories/{$story->id}", ['reason' => 'Clear policy violation'])->assertRedirect();

        $rows = AdminAuditLog::query()->whereIn('action', ['stories.hidden', 'stories.shown', 'stories.deleted'])->orderBy('id')->get();
        $this->assertSame(['stories.hidden', 'stories.shown', 'stories.deleted'], $rows->pluck('action')->all());
        foreach ($rows as $row) {
            $this->assertSame($admin->id, $row->admin_user_id);
            $this->assertSame((string) $story->id, $row->subject_id);
        }
        $this->assertSame('Check later', $rows[0]->reason);
        $this->assertSame('Clear policy violation', $rows[2]->reason);
        $this->assertNull(Story::withTrashed()->find($story->id));
    }

    // ------------------------------------------------------------ no leaks after delete

    public function test_soft_deleted_story_activity_does_not_leak_through_other_endpoints(): void
    {
        [$owner, $viewer, $story] = $this->liveStory();
        $keep = $this->storyRow($owner);
        StoryComment::query()->create(['story_id' => $story->id, 'user_id' => $viewer->id, 'body' => 'LEAKCHECK-comment']);
        DB::table('story_reactions')->insert(['story_id' => $story->id, 'user_id' => $viewer->id, 'reaction' => '🔥', 'created_at' => now(), 'updated_at' => now()]);
        $story->delete();

        $this->asMember($owner)->getJson('/api/v1/notifications')->assertOk();
        $this->assertStringNotContainsString('LEAKCHECK', (string) $this->getJson('/api/v1/notifications')->getContent());
        $mine = $this->getJson('/api/v1/home/stories/mine')->assertOk()->json('data');
        $this->assertSame([$keep->id], collect($mine)->pluck('id')->all());
        $this->assertStringNotContainsString('LEAKCHECK', json_encode($mine));

        $this->asMember($viewer);
        $snapshot = $this->getJson('/api/v1/home')->assertOk();
        $this->assertSame([$keep->id], collect($snapshot->json('stories'))->pluck('id')->all());
        $this->assertStringNotContainsString('LEAKCHECK', (string) $snapshot->getContent());
        $feed = $this->getJson('/api/v1/home/stories')->assertOk();
        $this->assertSame([$keep->id], collect($feed->json('data'))->pluck('id')->all());
        $this->assertStringNotContainsString('LEAKCHECK', (string) $feed->getContent());
    }

    public function test_story_report_admin_pages_cope_with_hidden_and_deleted_stories(): void
    {
        [$owner, $viewer, $story] = $this->liveStory();
        $report = StoryReport::query()->create(['story_id' => $story->id, 'reporter_user_id' => $viewer->id, 'category' => 'spam', 'status' => 'open', 'priority' => 'normal']);
        $this->loginAdmin('content-moderator');

        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => true])->assertRedirect();
        $this->get('/admin/story-reports')->assertOk();
        $this->get("/admin/story-reports/{$report->id}")->assertOk()->assertInertia(fn ($p) => $p->where('report.reportedUserId', $owner->id));

        // An admin delete is permanent: the story and its reports are removed, so the pages simply show nothing.
        $this->delete("/admin/stories/{$story->id}", ['reason' => 'Clear policy violation'])->assertRedirect();
        $this->get('/admin/story-reports')->assertOk()->assertInertia(fn ($p) => $p->where('reports.total', 0));
        $this->get("/admin/story-reports/{$report->id}")->assertNotFound();
        $this->get('/admin/dashboard')->assertOk();
        $this->get('/admin/stories?deleted=only')->assertOk()->assertInertia(fn ($p) => $p->where('stories.total', 0));
        $this->get('/admin/stories?deleted=without')->assertOk()->assertInertia(fn ($p) => $p->where('stories.total', 0));
        $this->get('/admin/stories?deleted=bogus')->assertStatus(302);
    }

    // ------------------------------------------------------------ upload hardening

    public function test_daily_cap_counts_hidden_stories_and_an_owner_or_admin_delete_frees_its_upload(): void
    {
        StorySetting::current()->forceFill(['daily_submission_limit' => 2])->save();
        $owner = $this->member('girl');
        $deleted = $this->storyRow($owner);
        $hidden = $this->storyRow($owner);
        $hidden->forceFill(['hidden_at' => now()])->save();

        // Both count: the cap is reached.
        $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)->assertStatus(429);

        // The member deletes one: its upload is free again; the hidden one still counts.
        $this->asMember($owner)->deleteJson("/api/v1/home/stories/{$deleted->id}")->assertOk();
        $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('b.jpg')], self::JSON)->assertCreated();
        $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('c.jpg')], self::JSON)->assertStatus(429);

        // An admin deletion purges the row, so it no longer counts either (only hidden or removed rows still do).
        StorySetting::current()->forceFill(['daily_submission_limit' => 3])->save();
        $adminDeleted = $this->storyRow($owner);
        $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('d.jpg')], self::JSON)->assertStatus(429);
        $this->loginAdmin('content-moderator');
        $this->delete("/admin/stories/{$adminDeleted->id}", ['reason' => 'Clear policy violation'])->assertRedirect();
        $this->assertNull(Story::withTrashed()->find($adminDeleted->id));
        $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('e.jpg')], self::JSON)->assertCreated();
    }

    public function test_settings_report_the_daily_cap_and_what_is_left_today(): void
    {
        StorySetting::current()->forceFill(['daily_submission_limit' => 2])->save();
        $owner = $this->member('girl');

        $this->asMember($owner)->getJson('/api/v1/home/stories/settings')->assertOk()
            ->assertJsonPath('daily_submission_limit', 2)
            ->assertJsonPath('submissions_remaining_today', 2);

        // Yesterday's story does not count; today's does.
        $this->storyRow($owner)->forceFill(['created_at' => now('UTC')->subDay()->startOfDay()])->save();
        $this->storyRow($owner);
        $this->asMember($owner)->getJson('/api/v1/home/stories/settings')->assertOk()
            ->assertJsonPath('submissions_remaining_today', 1);

        $last = $this->storyRow($owner);
        $this->asMember($owner)->getJson('/api/v1/home/stories/settings')->assertOk()
            ->assertJsonPath('submissions_remaining_today', 0);
        $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)->assertStatus(429);

        // Deleting one gives its upload back.
        $this->asMember($owner)->deleteJson("/api/v1/home/stories/{$last->id}")->assertOk();
        $this->asMember($owner)->getJson('/api/v1/home/stories/settings')->assertOk()
            ->assertJsonPath('submissions_remaining_today', 1);
    }

    /** @return array<string, array{string, string, string}> */
    public static function disguisedFiles(): array
    {
        return [
            'php as jpg' => ['shell.jpg', 'image/jpeg', "<?php system(\$_GET['c']); ?>"],
            'html as png' => ['page.png', 'image/png', '<html><script>alert(1)</script></html>'],
            'svg as webp' => ['x.webp', 'image/webp', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>'],
            'html as gif' => ['x.gif', 'image/gif', '<html><script>alert(1)</script></html>'],
            'text as heic' => ['x.heic', 'image/heic', 'not an image at all'],
            'text as mp4' => ['clip.mp4', 'video/mp4', 'not a video at all'],
            'polyglot php after jpeg magic is not an image' => ['x.jpg', 'image/jpeg', "\xFF\xD8\xFF\xE0<?php echo 1;"],
        ];
    }

    #[DataProvider('disguisedFiles')]
    public function test_disguised_non_media_files_are_rejected_and_not_stored(string $name, string $mime, string $content): void
    {
        $owner = $this->member('girl');
        $fake = UploadedFile::fake()->createWithContent($name, $content);
        $file = new UploadedFile($fake->getPathname(), $name, $mime, null, true);

        $this->asMember($owner)->post('/api/v1/home/stories', ['media' => $file], self::JSON)->assertStatus(422)->assertJsonValidationErrors('media');

        $this->assertSame(0, Story::withTrashed()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('website/stories'));
    }

    public function test_caption_xss_is_kept_as_inert_text_and_over_long_captions_are_rejected(): void
    {
        $owner = $this->member('girl');
        $viewer = $this->member('boy');
        $xss = '<script>alert(1)</script><img src=x onerror=alert(2)>';

        $id = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg'), 'caption' => $xss], self::JSON)
            ->assertCreated()->json('data.id');
        $this->approveStory($id);

        $caption = Story::query()->findOrFail($id)->caption;
        $this->assertIsString($caption);
        // Either stored verbatim (client escapes) or sanitised; it must never become executable markup in JSON.
        $response = $this->asMember($viewer)->get("/api/v1/home/stories/{$id}", self::JSON)->assertOk();
        $this->assertSame('application/json', explode(';', (string) $response->headers->get('Content-Type'))[0]);
        $this->assertSame($caption, $response->json('data.caption'));

        $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('b.jpg'), 'caption' => str_repeat('a', 241)], self::JSON)
            ->assertStatus(422)->assertJsonValidationErrors('caption');
        $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('c.jpg'), 'caption' => ['x']], self::JSON)
            ->assertStatus(422)->assertJsonValidationErrors('caption');
    }

    public function test_comment_markup_is_stripped_and_markup_only_comments_are_rejected(): void
    {
        [, $viewer, $story] = $this->liveStory();
        $this->asMember($viewer);

        $this->postJson("/api/v1/home/stories/{$story->id}/comments", ['body' => '<script>alert(1)</script>Hello'])->assertSuccessful();
        $this->assertStringNotContainsString('<', StoryComment::query()->firstOrFail()->body);
        $this->postJson("/api/v1/home/stories/{$story->id}/comments", ['body' => '<b></b>'])->assertStatus(422);
    }

    public function test_new_story_is_pending_and_visible_to_the_eligible_viewer_only_once_approved(): void
    {
        StorySetting::current()->forceFill(['media_review_required' => true])->save();
        $owner = $this->member('girl');
        $viewer = $this->member('boy');

        $id = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)->assertCreated()->json('data.id');

        $this->asMember($viewer)->getJson('/api/v1/home/stories')->assertOk()->assertJsonMissing(['id' => $id]);
        $this->approveStory($id);
        $this->asMember($viewer)->getJson('/api/v1/home/stories')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->getJson('/api/v1/home')->assertOk()->assertJsonPath('stories.0.id', $id);
    }

    // ------------------------------------------------------------ PHP limits and 413

    /** @return array<string, array{string|false|null, int|null}> */
    public static function iniValues(): array
    {
        return [
            '2M' => ['2M', 2 * 1048576],
            'lowercase 2m' => ['2m', 2 * 1048576],
            '512K' => ['512K', 512 * 1024],
            '1G' => ['1G', 1073741824],
            'plain bytes' => ['1048576', 1048576],
            'padded' => ['  8M ', 8 * 1048576],
            'zero' => ['0', null],
            'minus one' => ['-1', null],
            'negative megabytes' => ['-2M', null],
            'empty' => ['', null],
            'whitespace' => ['   ', null],
            'false' => [false, null],
            'null' => [null, null],
            'garbage' => ['abc', null],
            'unit only' => ['M', null],
            'unknown unit' => ['5T', null],
        ];
    }

    #[DataProvider('iniValues')]
    public function test_php_ini_shorthand_parsing(string|false|null $input, ?int $expected): void
    {
        $this->assertSame($expected, (new PhpUploadLimits)->parse($input));
    }

    public function test_php_ini_parsing_never_throws_on_absurd_values(): void
    {
        $php = new PhpUploadLimits;
        foreach (['99999999999G', '99999999999999999999', '9223372036854775807K'] as $value) {
            $result = $php->parse($value);
            $this->assertTrue($result === null || $result > 0, "parse({$value}) returned a non-positive value");
        }
    }

    public function test_settings_endpoint_reports_effective_limits_and_uses_the_smaller_php_cap(): void
    {
        $this->fakePhpLimits(1024 * 1024, 4 * 1024 * 1024);
        StorySetting::current()->forceFill(['max_image_size_kb' => 5000, 'max_video_size_kb' => 35000, 'max_video_duration_seconds' => 30])->save();
        $member = $this->member('boy');

        $data = $this->asMember($member)->getJson('/api/v1/home/stories/settings')->assertOk()->json();
        $this->assertSame(1024 * 1024, $data['max_image_bytes']);
        $this->assertSame(1024 * 1024, $data['max_video_bytes']);
        $this->assertSame(30, $data['max_video_seconds']);
    }

    public function test_413_response_is_json_with_a_message_for_api_and_not_json_elsewhere(): void
    {
        $limit = (new PhpUploadLimits)->postMaxSizeBytes();
        if ($limit === null) {
            $this->markTestSkipped('post_max_size is unlimited in this PHP configuration.');
        }
        $server = ['CONTENT_LENGTH' => $limit + 1, 'CONTENT_TYPE' => 'multipart/form-data; boundary=x'];

        $response = $this->call('POST', '/api/v1/home/stories', [], [], [], $server + ['HTTP_ACCEPT' => 'application/json']);
        $response->assertStatus(413);
        $json = $response->json();
        $this->assertIsArray($json);
        $this->assertSame('This file is too large to upload.', $json['message']);
        $this->assertStringContainsString('json', (string) $response->headers->get('Content-Type'));

        // Without an Accept header the API route still answers JSON.
        $this->call('POST', '/api/v1/home/stories', [], [], [], $server)->assertStatus(413)->assertJsonPath('message', 'This file is too large to upload.');
        // A body exactly at the limit is not rejected as too large.
        $this->assertNotSame(413, $this->call('POST', '/api/v1/home/stories', [], [], [], ['CONTENT_LENGTH' => $limit, 'CONTENT_TYPE' => 'multipart/form-data; boundary=x'])->getStatusCode());
    }

    // ------------------------------------------------------------ favorites and blocks

    public function test_every_listed_favorite_opens_with_200_and_blocking_removes_it_in_either_direction(): void
    {
        $viewer = $this->member('boy');
        $girls = [$this->member('girl'), $this->member('girl'), $this->member('girl')];
        foreach ($girls as $girl) {
            $girl->forceFill(['presence_status' => 'online', 'last_seen_at' => now()])->save();
            UserInteraction::query()->create(['user_id' => $viewer->id, 'target_user_id' => $girl->id, 'type' => 'like']);
        }

        $ids = fn (): array => collect($this->asMember($viewer)->getJson('/api/v1/home/favorites')->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        $expected = collect($girls)->pluck('id')->sort()->values()->all();
        $this->assertSame($expected, $ids());
        foreach ($ids() as $id) {
            $this->getJson("/api/v1/home/profiles/{$id}")->assertOk();
        }

        UserInteraction::query()->create(['user_id' => $viewer->id, 'target_user_id' => $girls[0]->id, 'type' => 'block']);
        UserInteraction::query()->create(['user_id' => $girls[1]->id, 'target_user_id' => $viewer->id, 'type' => 'block']);
        $this->assertSame([$girls[2]->id], $ids());
        $this->getJson("/api/v1/home/profiles/{$girls[0]->id}")->assertNotFound();
        $this->getJson("/api/v1/home/profiles/{$girls[1]->id}")->assertNotFound();
    }

    public function test_unrelated_blocks_never_affect_feed_snapshot_or_direct_access(): void
    {
        [$owner, $viewer, $story] = $this->liveStory();
        $x = $this->member('girl');
        $y = $this->member('boy');
        $blocks = [
            [$viewer, $x], [$x, $viewer], [$owner, $x], [$x, $owner], [$viewer, $y], [$y, $owner], [$x, $y],
        ];
        foreach ($blocks as [$from, $to]) {
            UserInteraction::query()->create(['user_id' => $from->id, 'target_user_id' => $to->id, 'type' => 'block']);
        }

        $this->asMember($viewer);
        $this->getJson("/api/v1/home/stories/{$story->id}")->assertOk();
        $this->assertContains($story->id, collect($this->getJson('/api/v1/home/stories')->json('data'))->pluck('id')->all());
        $this->assertContains($story->id, collect($this->getJson('/api/v1/home')->json('stories'))->pluck('id')->all());
        $this->postJson("/api/v1/home/stories/{$story->id}/comments", ['body' => 'hi'])->assertSuccessful();
    }

    /** @return array<string, array{bool}> */
    public static function blockDirections(): array
    {
        return ['viewer blocked owner' => [true], 'owner blocked viewer' => [false]];
    }

    #[DataProvider('blockDirections')]
    public function test_a_pair_block_hides_the_story_everywhere_in_either_direction(bool $viewerBlocks): void
    {
        [$owner, $viewer, $story] = $this->liveStory();
        UserInteraction::query()->create([
            'user_id' => ($viewerBlocks ? $viewer : $owner)->id,
            'target_user_id' => ($viewerBlocks ? $owner : $viewer)->id,
            'type' => 'block',
        ]);

        $this->asMember($viewer);
        $this->getJson("/api/v1/home/stories/{$story->id}")->assertNotFound();
        $this->get(route('api.website.home.story-media', ['story' => $story->id]))->assertNotFound();
        $this->assertSame([], $this->getJson('/api/v1/home/stories')->json('data'));
        $this->assertSame([], $this->getJson('/api/v1/home')->json('stories'));
        $this->postJson("/api/v1/home/stories/{$story->id}/reports", ['category' => 'spam'])->assertNotFound();
    }

    // ------------------------------------------------------------ helpers

    private function asMember(User $user): static
    {
        Auth::forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function hide(Story $story): void
    {
        $story->forceFill(['hidden_at' => now(), 'hidden_by' => null])->save();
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

    /** @return array{User, User, Story} */
    private function liveStory(): array
    {
        $owner = $this->member('girl');
        $viewer = $this->member('boy');

        return [$owner, $viewer, $this->storyRow($owner)];
    }

    private function storyRow(User $owner): Story
    {
        $path = UploadedFile::fake()->image('story.jpg')->store('website/stories', 'local');

        return Story::query()->create([
            'user_id' => $owner->id,
            'media_type' => 'image',
            'media_path' => $path,
            'status' => 'approved',
            'approved_at' => now()->subHour(),
            'published_at' => now()->subHour(),
            'expires_at' => now()->addDay(),
        ]);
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
            'name' => 'Qa Admin',
            'email' => $roleSlug.'@qa-stories.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }

    /** @param list<string> $permissions */
    private function loginAdminWith(array $permissions): AdminUser
    {
        $role = AdminRole::query()->create(['name' => 'Custom', 'slug' => 'qa-'.md5(implode(',', $permissions)), 'is_system' => false]);
        $role->permissions()->sync(AdminPermission::query()->whereIn('slug', $permissions)->pluck('id')->all());
        $admin = AdminUser::query()->create([
            'name' => 'Qa Custom',
            'email' => 'custom@qa-stories.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach($role->id);
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
