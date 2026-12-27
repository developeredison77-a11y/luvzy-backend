<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\StoryReported;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\HostCallPlan;
use App\Models\Interest;
use App\Models\Story;
use App\Models\StoryReport;
use App\Models\StorySetting;
use App\Models\StoryStatusHistory;
use App\Models\User;
use App\Models\UserInteraction;
use App\Services\Media\MediaMetadataStripper;
use App\Services\Media\StrippedMedia;
use App\Services\Stories\PhpUploadLimits;
use App\Services\Stories\StoryMediaInspector;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Safety net (auto-hide), metadata stripping, block bypass, generic 404s and admin-facing fixes for stories. */
final class StoryHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const JSON = ['Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(AdminAccessSeeder::class);
        $this->app->instance(PhpUploadLimits::class, new class extends PhpUploadLimits
        {
            public function uploadMaxFilesizeBytes(): ?int
            {
                return null;
            }

            public function postMaxSizeBytes(): ?int
            {
                return null;
            }
        });
    }

    // ---------------------------------------------------------------- S1 auto-hide after reports

    public function test_story_is_hidden_automatically_after_reports_from_three_distinct_members(): void
    {
        [$owner, $story] = $this->ownerWithStory();
        $reporters = $this->reporters(3);

        foreach (array_slice($reporters, 0, 2) as $reporter) {
            $this->report($reporter, $story)->assertCreated();
        }
        $this->assertNull($story->fresh()->hidden_at);
        // The same member reporting again is a duplicate and never counts twice.
        $this->report($reporters[0], $story)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertNull($story->fresh()->hidden_at);

        $this->report($reporters[2], $story)->assertCreated();

        $fresh = $story->fresh();
        $this->assertNotNull($fresh->hidden_at);
        $this->assertNull($fresh->hidden_by);
        $this->assertStringContainsString('3 different members', $fresh->hidden_reason);
        $this->assertSame('approved', $fresh->status);
        Storage::disk('local')->assertExists($fresh->media_path);
        $this->assertDatabaseHas('story_status_histories', [
            'story_id' => $story->id, 'admin_user_id' => null, 'from_status' => 'approved', 'to_status' => 'hidden',
        ]);

        // Members no longer reach it; the owner still sees it, marked hidden.
        $viewer = $this->member('boy');
        $this->asMember($viewer)->getJson("/api/v1/home/stories/{$story->id}")->assertNotFound();
        $this->assertSame([], $this->getJson('/api/v1/home/stories')->json('data'));
        $this->asMember($owner)->getJson('/api/v1/home/stories/mine')->assertOk()->assertJsonPath('data.0.status', 'hidden');
    }

    public function test_auto_hide_is_idempotent_and_never_unhides_or_rehides_after_an_admin_decision(): void
    {
        [, $story] = $this->ownerWithStory();
        $reporters = $this->reporters(5);
        foreach (array_slice($reporters, 0, 3) as $reporter) {
            $this->report($reporter, $story)->assertCreated();
        }
        $hiddenAt = $story->fresh()->hidden_at;
        $this->assertNotNull($hiddenAt);

        // Members can no longer reach it, and a replayed event changes nothing: same timestamp, one history row.
        $this->report($reporters[3], $story)->assertNotFound();
        $late = StoryReport::query()->create(['story_id' => $story->id, 'reporter_user_id' => $reporters[3]->id, 'category' => 'spam', 'status' => 'open', 'priority' => 'normal', 'dedupe_key' => 'late']);
        event(new StoryReported($story, $late));
        event(new StoryReported($story, $late));
        $this->assertEquals($hiddenAt, $story->fresh()->hidden_at);
        $this->assertSame(1, StoryStatusHistory::query()->where('story_id', $story->id)->where('to_status', 'hidden')->count());

        // An administrator shows it again after review: a later report must not hide it a second time.
        $this->loginAdmin('content-moderator');
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => false])->assertRedirect();
        $this->assertNull($story->fresh()->hidden_at);
        $this->assertNull($story->fresh()->hidden_reason);
        $this->report($reporters[4], $story)->assertCreated();
        $this->assertNull($story->fresh()->hidden_at);
    }

    public function test_auto_hide_ignores_dismissed_reports_and_can_be_disabled(): void
    {
        [, $story] = $this->ownerWithStory();
        $reporters = $this->reporters(4);
        $this->report($reporters[0], $story)->assertCreated();
        $this->report($reporters[1], $story)->assertCreated();
        StoryReport::query()->where('reporter_user_id', $reporters[1]->id)->update(['status' => 'dismissed']);
        $this->report($reporters[2], $story)->assertCreated();
        $this->assertNull($story->fresh()->hidden_at, 'a dismissed report must not count');

        config(['stories.auto_hide_report_threshold' => 0]);
        $this->report($reporters[3], $story)->assertCreated();
        $this->assertNull($story->fresh()->hidden_at, '0 disables the automatic hide');

        config(['stories.auto_hide_report_threshold' => 2]);
        [, $other] = $this->ownerWithStory();
        $this->report($reporters[0], $other)->assertCreated();
        $this->report($reporters[1], $other)->assertCreated();
        $this->assertNotNull($other->fresh()->hidden_at, 'the threshold is configurable');
    }

    public function test_auto_hidden_story_shows_in_admin_list_and_detail_with_a_system_actor(): void
    {
        [, $story] = $this->ownerWithStory();
        foreach ($this->reporters(3) as $reporter) {
            $this->report($reporter, $story)->assertCreated();
        }
        $this->loginAdmin('content-moderator');

        $this->get('/admin/stories')->assertOk()->assertInertia(fn ($page) => $page
            ->where('stories.data.0.hidden', true)
            ->where('stories.data.0.hiddenBySystem', true)
            ->where('stories.data.0.hiddenReason', fn ($reason) => str_contains($reason, '3 different members'))
            ->missing('analytics'));

        $this->get("/admin/stories/{$story->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->where('story.hiddenBySystem', true)
            ->where('story.history.0.to', 'hidden')
            ->where('story.history.0.actor', 'System (auto-hidden after reports)'));
    }

    // ---------------------------------------------------------------- S2 metadata stripping

    public function test_story_image_is_stored_without_exif_gps_and_orientation_is_applied(): void
    {
        $owner = $this->member('girl');
        $source = $this->jpegWithGps(40, 20, 6);
        $this->assertSame(6, exif_read_data('data://image/jpeg;base64,'.base64_encode($source))['Orientation']);
        $this->assertArrayHasKey('GPSLatitude', exif_read_data('data://image/jpeg;base64,'.base64_encode($source)));

        $response = $this->asMember($owner)->post('/api/v1/home/stories', [
            'media' => UploadedFile::fake()->createWithContent('photo.jpg', $source),
        ], self::JSON)->assertCreated();

        $story = Story::query()->findOrFail($response->json('data.id'));
        $stored = Storage::disk('local')->get($story->media_path);
        $this->assertCleanJpeg($stored);
        $this->assertSame(strlen($stored), $story->media_size_bytes, 'media_size_bytes is recomputed after stripping');
        $this->assertNotSame(strlen($source), $story->media_size_bytes);
        $this->assertSame([20, 40], array_slice(getimagesizefromstring($stored), 0, 2), 'orientation 6 is applied before the tag is dropped');
        $image = imagecreatefromstring($stored);
        $top = imagecolorsforindex($image, imagecolorat($image, 10, 5));
        $bottom = imagecolorsforindex($image, imagecolorat($image, 10, 35));
        $this->assertGreaterThan(200, $top['red']);
        $this->assertLessThan(60, $bottom['red']);
        $this->assertStringEndsWith('.jpg', $story->media_path);
    }

    /** @return array<string, array{string}> */
    public static function imageDrivers(): array
    {
        return ['imagick' => ['imagick'], 'gd' => ['gd']];
    }

    #[DataProvider('imageDrivers')]
    public function test_each_image_driver_strips_jpeg_and_png_metadata(string $driver): void
    {
        if (! extension_loaded($driver)) {
            $this->markTestSkipped("The {$driver} extension is not installed.");
        }
        $stripper = new MediaMetadataStripper($driver);

        $jpegPath = $this->temp($this->jpegWithGps(40, 20, 3));
        $jpeg = $stripper->image($jpegPath);
        $this->assertCleanJpeg((string) file_get_contents($jpeg->path));
        $this->assertSame('jpg', $jpeg->extension);
        $jpeg->discard();
        $this->assertFileDoesNotExist($jpeg->path);

        $pngPath = $this->temp($this->pngWithTextChunk('Comment', 'SECRET-GPS-12.34N'));
        $this->assertStringContainsString('SECRET-GPS', (string) file_get_contents($pngPath));
        $png = $stripper->image($pngPath);
        $bytes = (string) file_get_contents($png->path);
        $this->assertStringNotContainsString('SECRET-GPS', $bytes);
        $this->assertSame(IMAGETYPE_PNG, getimagesizefromstring($bytes)[2]);
        $png->discard();

        $gifPath = $this->temp($this->gifWithComment('SECRET-GPS-12.34N'));
        $this->assertStringContainsString('SECRET-GPS', (string) file_get_contents($gifPath));
        $gif = $stripper->image($gifPath);
        $bytes = (string) file_get_contents($gif->path);
        $this->assertSame('gif', $gif->extension);
        $this->assertStringNotContainsString('SECRET-GPS', $bytes);
        $this->assertSame(IMAGETYPE_GIF, getimagesizefromstring($bytes)[2]);
        $gif->discard();
    }

    public function test_imagick_keeps_every_frame_of_an_animated_gif(): void
    {
        if (! extension_loaded('imagick')) {
            $this->markTestSkipped('The imagick extension is not installed.');
        }
        $animation = new \Imagick;
        foreach ([[255, 0, 0], [0, 0, 255]] as [$r, $g, $b]) {
            $frame = new \Imagick;
            $frame->newImage(16, 16, new \ImagickPixel("rgb($r,$g,$b)"));
            $frame->setImageFormat('gif');
            $frame->setImageDelay(10);
            $animation->addImage($frame);
        }
        $animation->setImageIterations(0);
        $source = $this->temp($animation->getImagesBlob());

        $out = (new MediaMetadataStripper('imagick'))->image($source);
        $this->assertSame('gif', $out->extension);
        $check = new \Imagick;
        $check->readImageBlob((string) file_get_contents($out->path));
        $this->assertGreaterThan(1, $check->getNumberImages());
        $out->discard();
    }

    public function test_imagick_converts_heic_to_jpeg_when_it_can_decode_it(): void
    {
        if (! extension_loaded('imagick') || \Imagick::queryFormats('HEIC') === []) {
            $this->markTestSkipped('Imagick with HEIC support is not installed.');
        }
        $heic = new \Imagick;
        $heic->newImage(32, 24, new \ImagickPixel('red'));
        $heic->setImageFormat('heic');
        $source = $this->temp($heic->getImageBlob());

        $out = (new MediaMetadataStripper('imagick'))->image($source);
        $this->assertSame('jpg', $out->extension);
        $this->assertSame(IMAGETYPE_JPEG, getimagesizefromstring((string) file_get_contents($out->path))[2]);
        $out->discard();
    }

    public function test_gd_driver_applies_every_exif_orientation(): void
    {
        $stripper = new MediaMetadataStripper('gd');
        // 40x20 with the left half red. Orientations 5-8 swap the dimensions.
        foreach ([1 => [40, 20], 2 => [40, 20], 3 => [40, 20], 4 => [40, 20], 5 => [20, 40], 6 => [20, 40], 7 => [20, 40], 8 => [20, 40]] as $orientation => $size) {
            $out = $stripper->image($this->temp($this->jpegWithGps(40, 20, $orientation)));
            $this->assertSame($size, array_slice(getimagesize($out->path), 0, 2), "orientation {$orientation}");
            $out->discard();
        }
    }

    public function test_image_that_cannot_be_processed_is_rejected_with_422_and_nothing_is_stored(): void
    {
        $this->app->instance(MediaMetadataStripper::class, new class extends MediaMetadataStripper
        {
            public function strip(UploadedFile $file, string $field = 'media', ?int $maxVideoDurationSeconds = null): StrippedMedia
            {
                throw ValidationException::withMessages([$field => 'The image could not be processed safely. Please upload a different photo.']);
            }
        });
        $owner = $this->member('girl');

        $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)
            ->assertUnprocessable()->assertJsonValidationErrors('media');

        $this->assertSame(0, Story::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_story_video_is_remuxed_without_metadata_and_stays_playable(): void
    {
        $this->requireFfmpeg();
        $source = $this->makeVideo('mp4', ['title' => 'SECRET-TITLE', 'location' => '+12.3456+045.6789/', 'comment' => 'SECRET-COMMENT']);
        $this->assertStringContainsString('SECRET-TITLE', (string) file_get_contents($source));
        $owner = $this->member('girl');

        $response = $this->asMember($owner)->post('/api/v1/home/stories', [
            'media' => new UploadedFile($source, 'clip.mp4', 'video/mp4', null, true),
        ], self::JSON)->assertCreated()->assertJsonPath('data.media_type', 'video');

        $story = Story::query()->findOrFail($response->json('data.id'));
        $stored = Storage::disk('local')->get($story->media_path);
        foreach (['SECRET-TITLE', 'SECRET-COMMENT', '+12.3456'] as $needle) {
            $this->assertStringNotContainsString($needle, $stored);
        }
        $this->assertSame(strlen($stored), $story->media_size_bytes);
        $this->assertStringEndsWith('.mp4', $story->media_path);
        $probe = new Process([$this->binary('ffprobe'), '-v', 'error', '-show_entries', 'format=duration:format_tags', '-of', 'json', Storage::disk('local')->path($story->media_path)]);
        $probe->mustRun();
        $info = json_decode($probe->getOutput(), true);
        $this->assertGreaterThan(0.5, (float) $info['format']['duration']);
        $this->assertArrayNotHasKey('title', $info['format']['tags'] ?? []);
        $this->assertArrayNotHasKey('location', $info['format']['tags'] ?? []);
    }

    public function test_story_webm_video_is_remuxed_without_metadata(): void
    {
        $this->requireFfmpeg();
        $source = $this->makeVideo('webm', ['title' => 'SECRET-WEBM-TITLE']);
        $owner = $this->member('girl');

        $response = $this->asMember($owner)->post('/api/v1/home/stories', [
            'media' => new UploadedFile($source, 'clip.webm', 'video/webm', null, true),
        ], self::JSON)->assertCreated();

        $stored = Storage::disk('local')->get(Story::query()->findOrFail($response->json('data.id'))->media_path);
        $this->assertStringNotContainsString('SECRET-WEBM-TITLE', $stored);
        $this->assertStringEndsWith('.webm', Story::query()->latest('id')->value('media_path'));
    }

    public function test_video_is_rejected_with_422_when_ffmpeg_is_unavailable_and_nothing_is_stored(): void
    {
        $this->requireFfmpeg();
        $source = $this->makeVideo('mp4', []);
        config(['stories.ffmpeg_binary' => '/nonexistent/ffmpeg']);
        $owner = $this->member('girl');

        $this->asMember($owner)->post('/api/v1/home/stories', [
            'media' => new UploadedFile($source, 'clip.mp4', 'video/mp4', null, true),
        ], self::JSON)->assertUnprocessable()->assertJsonValidationErrors('media');

        $this->assertSame(0, Story::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_valid_mp4_and_webm_pass_the_pinned_ffprobe_inspection(): void
    {
        $this->requireFfmpeg();
        $inspector = app(StoryMediaInspector::class);
        foreach (['mp4' => 'video/mp4', 'webm' => 'video/webm'] as $extension => $mime) {
            $path = $this->makeVideo($extension, []);
            $duration = $inspector->inspect(new UploadedFile($path, "clip.{$extension}", $mime, null, true), 30);
            $this->assertEqualsWithDelta(1.0, $duration, 0.5, $extension);
        }
    }

    public function test_profile_photo_is_stored_without_exif(): void
    {
        $member = $this->member('girl');
        StorySetting::current()->forceFill(['media_review_required' => false])->save();

        $this->asMember($member)->post('/api/v1/home/profile/photo', [
            'profile_image' => UploadedFile::fake()->createWithContent('me.jpg', $this->jpegWithGps(60, 60, 1)),
        ], self::JSON)->assertOk();

        $path = $member->fresh()->profile_image_path;
        $this->assertStringStartsWith('user-profile-images/'.$member->id.'/submissions/', $path);
        $this->assertCleanJpeg(Storage::disk('local')->get($path));
    }

    public function test_daily_cap_is_checked_before_the_media_is_inspected(): void
    {
        $this->requireFfmpeg();
        $owner = $this->member('girl');
        StorySetting::current()->forceFill(['daily_submission_limit' => 1])->save();
        $this->storyRow($owner);
        // If the video were inspected first this would answer 422 (ffprobe is unavailable); the cap answers 429.
        config(['stories.ffprobe_binary' => '/nonexistent/ffprobe']);

        $this->asMember($owner)->post('/api/v1/home/stories', [
            'media' => new UploadedFile($this->makeVideo('mp4', []), 'clip.mp4', 'video/mp4', null, true),
        ], self::JSON)->assertStatus(429);
        $this->assertSame(1, Story::query()->count());
    }

    // ---------------------------------------------------------------- S3 block bypass

    public function test_blocked_members_are_excluded_from_every_member_list_in_both_directions(): void
    {
        $viewer = $this->member('boy');
        $visible = $this->online('girl', ['video_call_enabled' => true]);
        $blockedByMe = $this->online('girl', ['video_call_enabled' => true]);
        $blockedMe = $this->online('girl', ['video_call_enabled' => true]);
        foreach ([$visible, $blockedByMe, $blockedMe] as $girl) {
            $girl->forceFill(['profile_image_path' => 'profiles/'.$girl->id.'.jpg'])->save();
            Interest::query()->create(['user_id' => $girl->id, 'target_user_id' => $viewer->id]);
        }
        UserInteraction::query()->create(['user_id' => $viewer->id, 'target_user_id' => $blockedByMe->id, 'type' => 'block']);
        UserInteraction::query()->create(['user_id' => $blockedMe->id, 'target_user_id' => $viewer->id, 'type' => 'block']);
        $this->asMember($viewer);

        $home = $this->getJson('/api/v1/home')->assertOk();
        $this->assertSame([$visible->id], collect($home->json('people'))->pluck('id')->all());
        $this->assertSame([$visible->id], collect($home->json('interested_people'))->pluck('id')->all());
        $this->assertSame(1, $home->json('people_count'));
        $this->assertSame(1, $home->json('online_count'));
        $this->assertSame(1, $home->json('interest_count'));

        $active = $this->getJson('/api/v1/home/active-profiles')->assertOk();
        $this->assertSame([$visible->id], $this->decodeKeys($active->json('data')));
        $this->assertSame(1, $active->json('online_count'));

        $random = $this->getJson('/api/v1/home/random-call-profiles?mode=video')->assertOk();
        $this->assertSame([$visible->id], $this->decodeKeys($random->json('data')));

        $this->getJson('/api/v1/home/favorites')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/home/explore')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_community_posts_of_blocked_members_are_hidden(): void
    {
        $viewer = $this->member('boy');
        $friend = $this->member('girl');
        $blocked = $this->member('girl');
        $friend->communityPosts()->create(['body' => 'visible post']);
        $blocked->communityPosts()->create(['body' => 'blocked post']);
        UserInteraction::query()->create(['user_id' => $blocked->id, 'target_user_id' => $viewer->id, 'type' => 'block']);

        $this->asMember($viewer)->getJson('/api/v1/home')->assertOk()
            ->assertJsonCount(1, 'posts')->assertJsonPath('posts.0.body', 'visible post');
    }

    /** @return array<string, array{bool}> */
    public static function blockDirections(): array
    {
        return ['viewer blocked the member' => [true], 'member blocked the viewer' => [false]];
    }

    #[DataProvider('blockDirections')]
    public function test_new_likes_and_interests_across_a_block_are_rejected_but_removals_and_blocks_still_work(bool $viewerBlocks): void
    {
        $viewer = $this->member('boy');
        $girl = $this->online('girl');
        $key = $this->profileKey($girl);
        UserInteraction::query()->create([
            'user_id' => ($viewerBlocks ? $viewer : $girl)->id,
            'target_user_id' => ($viewerBlocks ? $girl : $viewer)->id,
            'type' => 'block',
        ]);
        $this->asMember($viewer);

        $this->putJson("/api/v1/home/active-profiles/{$key}/like", ['active' => true])->assertNotFound();
        $this->putJson("/api/v1/home/active-profiles/{$key}/interest", ['active' => true])->assertNotFound();
        foreach (['like', 'interest', 'follow'] as $type) {
            $this->putJson("/api/v1/home/interactions/{$girl->id}", ['type' => $type, 'active' => true])->assertNotFound();
        }
        $this->assertSame(0, UserInteraction::query()->where('user_id', $viewer->id)->where('type', '!=', 'block')->count());
        $this->assertSame(0, Interest::query()->where('user_id', $viewer->id)->count());

        // Undoing and blocking itself stay possible.
        $this->putJson("/api/v1/home/active-profiles/{$key}/like", ['active' => false])->assertOk();
        $this->putJson("/api/v1/home/interactions/{$girl->id}", ['type' => 'like', 'active' => false])->assertOk();
        $this->putJson("/api/v1/home/interactions/{$girl->id}", ['type' => 'block', 'active' => true])->assertOk();
    }

    public function test_likes_and_interests_work_without_a_block(): void
    {
        $viewer = $this->member('boy');
        $girl = $this->online('girl');
        $key = $this->profileKey($girl);
        $this->asMember($viewer);

        $this->putJson("/api/v1/home/active-profiles/{$key}/like", ['active' => true])->assertOk();
        $this->putJson("/api/v1/home/active-profiles/{$key}/interest", ['active' => true])->assertOk();
        $this->putJson("/api/v1/home/interactions/{$girl->id}", ['type' => 'follow', 'active' => true])->assertOk();
    }

    // ---------------------------------------------------------------- S4 generic 404

    public function test_api_not_found_responses_are_generic_but_deliberate_messages_are_kept(): void
    {
        $viewer = $this->member('boy');
        $this->asMember($viewer);

        $this->getJson('/api/v1/home/profiles/987654')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $this->getJson('/api/v1/home/stories/987654')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $this->getJson('/api/v1/chat/conversations/987654')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $this->getJson('/api/v1/definitely/not/a/route')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        // abort(404) without a message (a policy-style refusal) is generic too.
        $this->getJson('/api/v1/home/active-profiles/not-a-key/photo')->assertNotFound()->assertExactJson(['message' => 'Not found.']);

        StorySetting::current()->forceFill(['enabled' => false])->save();
        $this->getJson('/api/v1/home/stories')->assertNotFound()->assertJsonPath('message', 'Stories are currently unavailable.');
    }

    // ---------------------------------------------------------------- S6 feed rule parity, S7 retention

    public function test_paid_host_without_a_plan_is_not_in_the_feed_or_snapshot_and_story_is_not_viewable(): void
    {
        $this->seed(HostCallPlanSeeder::class);
        $owner = $this->member('girl');
        $owner->forceFill(['is_paid_host' => true, 'host_call_plan_id' => null])->save();
        $story = $this->storyRow($owner);
        $viewer = $this->member('boy');
        $this->asMember($viewer);

        $this->getJson("/api/v1/home/stories/{$story->id}")->assertNotFound();
        $this->assertSame([], $this->getJson('/api/v1/home/stories')->json('data'));
        $this->assertSame([], $this->getJson('/api/v1/home')->json('stories'));

        $owner->forceFill(['host_call_plan_id' => HostCallPlan::query()->where('slug', 'friendly')->value('id')])->save();
        $this->getJson("/api/v1/home/stories/{$story->id}")->assertOk();
        $this->assertSame([$story->id], collect($this->getJson('/api/v1/home/stories')->json('data'))->pluck('id')->all());
        $this->assertSame([$story->id], collect($this->getJson('/api/v1/home')->json('stories'))->pluck('id')->all());
    }

    public function test_prune_purges_expired_and_soft_deleted_stories_but_keeps_an_expired_reported_one(): void
    {
        $owner = $this->member('girl');
        $reporter = $this->member('boy');
        $trashed = $this->storyRow($owner, ['expires_at' => now()->subDay()]);
        $trashed->delete();
        $plain = $this->storyRow($owner, ['expires_at' => now()->subDay()]);
        $reported = $this->storyRow($owner, ['expires_at' => now()->subDay()]);
        StoryReport::query()->create(['story_id' => $reported->id, 'reporter_user_id' => $reporter->id, 'category' => 'spam', 'status' => 'open', 'priority' => 'normal']);

        $this->artisan('website:prune-expired-stories')->assertSuccessful();

        Storage::disk('local')->assertMissing($trashed->media_path);
        Storage::disk('local')->assertMissing($plain->media_path);
        $this->assertNull(Story::withTrashed()->find($trashed->id));
        $this->assertNull(Story::withTrashed()->find($plain->id));
        Storage::disk('local')->assertExists($reported->media_path);
        $this->assertSame($reported->media_path, Story::query()->findOrFail($reported->id)->media_path);
    }

    // ---------------------------------------------------------------- R10, R7, U1, U2, U3

    public function test_reported_tile_follows_the_deleted_filter(): void
    {
        $owner = $this->member('girl');
        $live = $this->storyRow($owner);
        $deleted = $this->storyRow($owner);
        $reporter = $this->member('boy');
        foreach ([$live, $deleted] as $story) {
            StoryReport::query()->create(['story_id' => $story->id, 'reporter_user_id' => $reporter->id, 'category' => 'spam', 'status' => 'open', 'priority' => 'normal', 'dedupe_key' => 'k'.$story->id]);
        }
        $deleted->delete();
        $this->loginAdmin('content-moderator');

        $this->get('/admin/stories')->assertInertia(fn ($page) => $page
            ->missing('analytics')->where('stories.total', 1));
        $this->get('/admin/stories?deleted=only')->assertInertia(fn ($page) => $page
            ->missing('analytics')->where('stories.total', 1));
    }

    public function test_a_freshly_uploaded_story_shows_as_pending_with_no_history_and_the_lifetime_to_apply(): void
    {
        $owner = $this->member('girl');
        $story = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.jpg')], self::JSON)
            ->assertCreated()->json('data.id');
        $this->loginAdmin('content-moderator');

        $this->get("/admin/stories/{$story}")->assertOk()->assertInertia(fn ($page) => $page
            ->where('story.status', 'pending')
            ->where('story.history', [])
            ->where('story.lifetimeDays', (int) StorySetting::current()->expiration_days)
            ->where('story.mediaAvailable', true));
    }

    public function test_admin_detail_reports_missing_media_and_the_media_route_stays_404(): void
    {
        $owner = $this->member('girl');
        $story = $this->storyRow($owner, ['expires_at' => now()->subDay()]);
        Storage::disk('local')->delete($story->media_path);
        $this->loginAdmin('content-moderator');

        $this->get("/admin/stories/{$story->id}")->assertOk()->assertInertia(fn ($page) => $page->where('story.mediaAvailable', false));
        $this->get("/admin/stories/{$story->id}/media")->assertNotFound();
    }

    public function test_chat_conversations_accept_an_empty_search_parameter(): void
    {
        $member = $this->member('boy');

        $this->actingAs($member)->getJson('/api/v1/chat/conversations?search=&page=1')->assertOk();
        $this->getJson('/api/v1/chat/conversations?search=ann&page=1')->assertOk();
        $this->getJson('/api/v1/chat/conversations?search[]=x')->assertUnprocessable();
    }

    // ---------------------------------------------------------------- helpers

    private function asMember(User $user): static
    {
        Auth::forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function report(User $reporter, Story $story): TestResponse
    {
        return $this->asMember($reporter)->postJson("/api/v1/home/stories/{$story->id}/reports", ['category' => 'spam']);
    }

    /** @return array{User, Story} */
    private function ownerWithStory(): array
    {
        $owner = $this->member('girl');

        return [$owner, $this->storyRow($owner)];
    }

    /** @return list<User> boys who can see and report a girl's story */
    private function reporters(int $count): array
    {
        return array_map(fn () => $this->member('boy'), range(1, $count));
    }

    private function storyRow(User $owner, array $overrides = []): Story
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
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    private function online(string $type, array $attributes = []): User
    {
        $user = $this->member($type);
        $user->forceFill(['presence_status' => 'online', 'last_seen_at' => now(), 'profile_image_path' => 'profiles/x.jpg', 'video_call_enabled' => true] + $attributes)->save();

        return $user;
    }

    private function profileKey(User $user): string
    {
        return rtrim(strtr(Crypt::encryptString((string) $user->getKey()), '+/', '-_'), '=');
    }

    /** @return list<int> user ids behind the encrypted profile keys of a list response */
    private function decodeKeys(array $rows): array
    {
        return array_map(static function (array $row): int {
            $encoded = strtr($row['profile_key'], '-_', '+/');

            return (int) Crypt::decryptString($encoded.str_repeat('=', (4 - strlen($encoded) % 4) % 4));
        }, $rows);
    }

    private function loginAdmin(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Story Admin',
            'email' => $roleSlug.'@story-hardening.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }

    /** A JPEG whose left half is red, carrying an EXIF APP1 segment with an Orientation tag and GPS latitude. */
    private function jpegWithGps(int $width, int $height, int $orientation): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, intdiv($width, 2) - 1, $height - 1, imagecolorallocate($image, 255, 0, 0));
        ob_start();
        imagejpeg($image, null, 95);
        $jpeg = (string) ob_get_clean();

        $tiff = 'II'.pack('v', 42).pack('V', 8)
            .pack('v', 2)
            .pack('vvVv', 0x0112, 3, 1, $orientation).pack('v', 0)
            .pack('vvVV', 0x8825, 4, 1, 38)
            .pack('V', 0)
            .pack('v', 2)
            .pack('vvV', 0x0001, 2, 2)."N\0\0\0"
            .pack('vvVV', 0x0002, 5, 3, 68)
            .pack('V', 0)
            .pack('VVVVVV', 12, 1, 34, 1, 56, 1);
        $app1 = "\xFF\xE1".pack('n', 2 + 6 + strlen($tiff))."Exif\0\0".$tiff;

        return substr($jpeg, 0, 2).$app1.substr($jpeg, 2);
    }

    private function pngWithTextChunk(string $keyword, string $text): string
    {
        $image = imagecreatetruecolor(16, 16);
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        $data = $keyword."\0".$text;
        $chunk = pack('N', strlen($data)).'tEXt'.$data.pack('N', crc32('tEXt'.$data));

        return substr($png, 0, 33).$chunk.substr($png, 33);
    }

    private function assertCleanJpeg(string $bytes): void
    {
        $this->assertSame(IMAGETYPE_JPEG, getimagesizefromstring($bytes)[2]);
        $this->assertStringNotContainsString("Exif\0\0", $bytes, 'an EXIF APP1 segment is still present');
        $this->assertStringNotContainsString('II*', $bytes);
        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes));
        $this->assertArrayNotHasKey('GPSLatitude', $exif ?: []);
        $this->assertArrayNotHasKey('Orientation', $exif ?: []);
    }

    private function gifWithComment(string $comment): string
    {
        $image = imagecreatetruecolor(8, 8);
        ob_start();
        imagegif($image);
        $gif = (string) ob_get_clean();

        return substr($gif, 0, -1)."\x21\xFE".chr(strlen($comment)).$comment."\x00".';';
    }

    private function temp(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'story-test-');
        file_put_contents($path, $contents);
        $this->beforeApplicationDestroyed(static fn () => @unlink($path));

        return $path;
    }

    private function binary(string $name): string
    {
        return (string) (new ExecutableFinder)->find($name);
    }

    private function requireFfmpeg(): void
    {
        if ($this->binary('ffmpeg') === '' || $this->binary('ffprobe') === '') {
            $this->markTestSkipped('ffmpeg/ffprobe are not installed.');
        }
    }

    /** @param array<string, string> $metadata */
    private function makeVideo(string $format, array $metadata): string
    {
        $path = tempnam(sys_get_temp_dir(), 'story-video-').'.'.$format;
        $command = [$this->binary('ffmpeg'), '-v', 'error', '-y', '-f', 'lavfi', '-i', 'testsrc=duration=1:size=160x120:rate=10', '-f', 'lavfi', '-i', 'sine=duration=1'];
        foreach ($metadata as $key => $value) {
            array_push($command, '-metadata', "{$key}={$value}");
        }
        array_push($command, ...($format === 'webm'
            ? ['-c:v', 'libvpx', '-b:v', '200k', '-c:a', 'libopus']
            : ['-c:v', 'libx264', '-c:a', 'aac']), ...['-shortest', $path]);
        $process = new Process($command);
        $process->setTimeout(60);
        $process->run();
        if (! $process->isSuccessful() || ! is_file($path) || filesize($path) === 0) {
            $this->markTestSkipped("ffmpeg cannot encode {$format} here: ".trim($process->getErrorOutput()));
        }
        $this->beforeApplicationDestroyed(static fn () => @unlink($path));

        return $path;
    }
}
