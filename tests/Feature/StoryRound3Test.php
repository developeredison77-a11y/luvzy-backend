<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\Story;
use App\Models\StoryComment;
use App\Models\StoryStatusHistory;
use App\Models\User;
use App\Models\UserInteraction;
use App\Services\Media\MediaMetadataStripper;
use App\Services\Stories\PhpUploadLimits;
use App\Support\ApiActionToast;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Final fix round: media hardening, admin visibility history, blocked-member comments, profile image stripping, toasts. */
final class StoryRound3Test extends TestCase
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

    // ---------------------------------------------------------------- F1 image memory guard and temp files

    public function test_gd_decode_is_refused_with_a_clear_422_when_the_image_would_not_fit_in_memory(): void
    {
        $before = $this->mediaTempFiles();
        $stripper = new class('gd') extends MediaMetadataStripper
        {
            protected function availableMemory(): ?int
            {
                return 4 * 1024 * 1024;
            }
        };
        $source = $this->temp($this->jpegWithGps(2000, 2000, 6));

        try {
            $stripper->image($source, 'media');
            $this->fail('A ValidationException was expected.');
        } catch (ValidationException $exception) {
            $this->assertSame('This image is too large to process. Try a smaller photo.', $exception->errors()['media'][0]);
        }
        $this->assertSame($before, $this->mediaTempFiles(), 'the temp file was removed');
    }

    public function test_gd_decode_proceeds_when_memory_is_unlimited_or_ample(): void
    {
        foreach ([null, 512 * 1024 * 1024] as $available) {
            $stripper = new class('gd', $available) extends MediaMetadataStripper
            {
                public function __construct(string $driver, private readonly ?int $available)
                {
                    parent::__construct($driver);
                }

                protected function availableMemory(): ?int
                {
                    return $this->available;
                }
            };
            $clean = $stripper->image($this->temp($this->jpegWithGps(40, 20, 6)));
            $this->assertSame([20, 40], array_slice(getimagesize($clean->path), 0, 2));
            $clean->discard();
        }
    }

    public function test_the_memory_guard_reads_the_real_memory_limit_and_treats_minus_one_as_unlimited(): void
    {
        $stripper = new class('gd') extends MediaMetadataStripper
        {
            public function available(): ?int
            {
                return $this->availableMemory();
            }
        };
        $original = (string) ini_get('memory_limit');
        try {
            ini_set('memory_limit', '-1');
            $this->assertNull($stripper->available());
            ini_set('memory_limit', '1G');
            $available = $stripper->available();
            $this->assertIsInt($available);
            $this->assertLessThanOrEqual(1024 ** 3, $available);
            $this->assertGreaterThan(0, $available);
        } finally {
            ini_set('memory_limit', $original);
        }
    }

    public function test_a_failed_image_strip_leaves_no_temp_file_behind(): void
    {
        $before = $this->mediaTempFiles();
        $stripper = new MediaMetadataStripper;

        try {
            $stripper->image($this->temp('not an image'));
            $this->fail('A ValidationException was expected.');
        } catch (ValidationException) {
            // Expected.
        }
        $this->assertSame($before, $this->mediaTempFiles());
    }

    public function test_hourly_prune_removes_stale_media_temp_files_only(): void
    {
        $stale = sys_get_temp_dir().DIRECTORY_SEPARATOR.'luvzy-media-'.bin2hex(random_bytes(6));
        $fresh = sys_get_temp_dir().DIRECTORY_SEPARATOR.'luvzy-media-'.bin2hex(random_bytes(6));
        touch($fresh);
        $other = tempnam(sys_get_temp_dir(), 'unrelated-');
        touch($stale, time() - 7200);
        $this->beforeApplicationDestroyed(static function () use ($stale, $fresh, $other): void {
            foreach ([$stale, $fresh, $other] as $file) {
                @unlink($file);
            }
        });

        Artisan::call('website:prune-expired-stories');

        $this->assertFileDoesNotExist($stale);
        $this->assertFileExists($fresh);
        $this->assertFileExists($other);
    }

    // ---------------------------------------------------------------- F7/F8/F9 video

    public function test_video_remux_keeps_only_the_first_video_and_audio_streams_dropping_cover_art(): void
    {
        $this->requireFfmpeg();
        $source = $this->makeVideoWithCoverArt();
        $stripper = new MediaMetadataStripper;

        $clean = $stripper->video($source, 'video/mp4', 'media', 30);

        $probe = new Process([$this->binary('ffprobe'), '-v', 'error', '-show_entries', 'stream=codec_type', '-of', 'json', $clean->path]);
        $probe->mustRun();
        $types = array_column(json_decode($probe->getOutput(), true)['streams'], 'codec_type');
        sort($types);
        $this->assertSame(['audio', 'video'], $types);
        $clean->discard();
    }

    public function test_remuxed_video_longer_than_the_limit_is_rejected_with_422_and_no_temp_file(): void
    {
        $this->requireFfmpeg();
        $source = $this->makeVideoWithCoverArt();
        $before = $this->mediaTempFiles();

        try {
            (new MediaMetadataStripper)->video($source, 'video/mp4', 'media', 0);
            $this->fail('A ValidationException was expected.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('no longer than 0 seconds', $exception->errors()['media'][0]);
        }
        $this->assertSame($before, $this->mediaTempFiles());
    }

    public function test_ffmpeg_is_only_derived_from_an_absolute_ffprobe_path(): void
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'luvzy-bin-'.bin2hex(random_bytes(4));
        mkdir($dir.'/bin', 0777, true);
        $ffmpeg = PHP_OS_FAMILY === 'Windows' ? 'ffmpeg.exe' : 'ffmpeg';
        file_put_contents($dir.'/bin/'.$ffmpeg, "#!/bin/sh\n");
        chmod($dir.'/bin/'.$ffmpeg, 0755);
        $stripper = new class extends MediaMetadataStripper
        {
            public function binary(): ?string
            {
                return $this->ffmpegBinary();
            }
        };
        $cwd = getcwd();
        $viaPath = (new ExecutableFinder)->find('ffmpeg');
        try {
            config(['stories.ffmpeg_binary' => null]);
            chdir($dir);
            config(['stories.ffprobe_binary' => 'bin/ffprobe']);
            $this->assertSame($viaPath, $stripper->binary(), 'a relative ffprobe path must not resolve ffmpeg against the working directory');
            config(['stories.ffprobe_binary' => 'ffprobe']);
            $this->assertSame($viaPath, $stripper->binary());
            config(['stories.ffprobe_binary' => $dir.'/bin/ffprobe']);
            $this->assertSame($dir.'/bin'.DIRECTORY_SEPARATOR.$ffmpeg, $stripper->binary(), 'an absolute ffprobe path uses the sibling ffmpeg');
        } finally {
            chdir($cwd);
            @unlink($dir.'/bin/'.$ffmpeg);
            @rmdir($dir.'/bin');
            @rmdir($dir);
        }
    }

    // ---------------------------------------------------------------- F3 / F11 admin hide and show history

    public function test_admin_hide_and_show_write_history_rows_with_the_admin_as_actor(): void
    {
        [, $story] = $this->ownerWithStory();
        $admin = $this->loginAdmin('content-moderator');

        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => true, 'reason' => 'Looks off'])->assertRedirect();
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => true])->assertRedirect();
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => false, 'reason' => 'Checked, fine'])->assertRedirect();
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => false])->assertRedirect();

        $rows = StoryStatusHistory::query()->where('story_id', $story->id)->orderBy('id')->get();
        $this->assertCount(2, $rows, 'repeating the current state writes nothing');
        $this->assertSame([$admin->id, 'approved', 'hidden', 'Looks off'], [$rows[0]->admin_user_id, $rows[0]->from_status, $rows[0]->to_status, $rows[0]->reason]);
        $this->assertSame([$admin->id, 'hidden', 'approved', 'Checked, fine'], [$rows[1]->admin_user_id, $rows[1]->from_status, $rows[1]->to_status, $rows[1]->reason]);

        $this->get("/admin/stories/{$story->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->where('story.history.0.from', 'hidden')
            ->where('story.history.0.to', 'approved')
            ->where('story.history.0.actor', 'Story Admin')
            ->where('story.history.1.to', 'hidden')
            ->where('story.history.1.actor', 'Story Admin'));
    }

    public function test_story_an_admin_has_shown_is_never_auto_hidden_again(): void
    {
        [, $story] = $this->ownerWithStory();
        $reporters = $this->reporters(6);
        foreach (array_slice($reporters, 0, 3) as $reporter) {
            $this->report($reporter, $story)->assertCreated();
        }
        $this->assertNotNull($story->fresh()->hidden_at, 'three reports hide it automatically');
        $this->loginAdmin('content-moderator');
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => false, 'reason' => 'Reviewed'])->assertRedirect();
        $this->assertNull($story->fresh()->hidden_at);

        foreach (array_slice($reporters, 3) as $reporter) {
            $this->report($reporter, $story)->assertCreated();
        }
        $this->assertNull($story->fresh()->hidden_at, 'the admin decision stands');
    }

    public function test_story_hidden_then_shown_by_an_admin_is_not_auto_hidden_by_later_reports(): void
    {
        [, $story] = $this->ownerWithStory();
        $this->loginAdmin('content-moderator');
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => true])->assertRedirect();
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => false])->assertRedirect();

        foreach ($this->reporters(3) as $reporter) {
            $this->report($reporter, $story)->assertCreated();
        }

        $this->assertNull($story->fresh()->hidden_at);
    }

    public function test_hidden_by_system_comes_from_the_history_row_not_from_hidden_by(): void
    {
        [, $auto] = $this->ownerWithStory();
        foreach ($this->reporters(3) as $reporter) {
            $this->report($reporter, $auto)->assertCreated();
        }
        [, $byAdmin] = $this->ownerWithStory();
        $admin = $this->loginAdmin('content-moderator');
        $this->patch("/admin/stories/{$byAdmin->id}/visibility", ['hidden' => true])->assertRedirect();
        // hidden_by lost (null) but the history says an administrator hid it: not the system.
        $byAdmin->forceFill(['hidden_by' => null])->save();
        // hidden_by set but the history says the system hid it: the system.
        $auto->forceFill(['hidden_by' => $admin->id])->save();

        $this->get("/admin/stories/{$auto->id}")->assertOk()->assertInertia(fn ($page) => $page->where('story.hiddenBySystem', true));
        $this->get("/admin/stories/{$byAdmin->id}")->assertOk()->assertInertia(fn ($page) => $page->where('story.hiddenBySystem', false));
        $this->get('/admin/stories')->assertOk()->assertInertia(fn ($page) => $page
            ->where('stories.data', fn ($rows) => collect($rows)->pluck('hiddenBySystem', 'id')->all() === [$byAdmin->id => false, $auto->id => true]));
    }

    public function test_visible_story_and_story_hidden_without_history_are_not_reported_as_system_hidden(): void
    {
        [, $visible] = $this->ownerWithStory();
        [, $legacy] = $this->ownerWithStory();
        $legacy->forceFill(['hidden_at' => now()])->save();
        $this->loginAdmin('content-moderator');

        $this->get("/admin/stories/{$visible->id}")->assertInertia(fn ($page) => $page->where('story.hiddenBySystem', false));
        $this->get("/admin/stories/{$legacy->id}")->assertInertia(fn ($page) => $page->where('story.hiddenBySystem', false));
    }

    // ---------------------------------------------------------------- F4 admin profile image + command

    public function test_admin_uploaded_member_photo_is_stored_without_exif(): void
    {
        $this->loginAdmin('operations-admin');
        $user = $this->member('girl');

        $this->post('/admin/users/'.$user->id, [
            '_method' => 'PATCH',
            'name' => $user->name,
            'video_call_enabled' => true,
            'audio_call_enabled' => true,
            'chat_enabled' => true,
            'reason' => 'Support approved a profile image update.',
            'profile_image' => UploadedFile::fake()->createWithContent('me.jpg', $this->jpegWithGps(60, 60, 1)),
        ])->assertRedirect();

        $path = $user->fresh()->profile_image_path;
        $this->assertStringStartsWith('user-profile-images/'.$user->id.'/', $path);
        $this->assertCleanJpeg(Storage::disk('local')->get($path));
        $this->assertSame([], $this->mediaTempFiles(), 'no stripping temp file is left behind');
    }

    public function test_strip_profile_images_command_dry_run_changes_nothing_and_real_run_cleans_in_place(): void
    {
        $disk = Storage::disk('local');
        $dirty = $this->jpegWithGps(40, 20, 3);
        $png = $this->pngWithTextChunk('Comment', 'SECRET-GPS-12.34N');
        $disk->put('user-profile-images/1/a.jpg', $dirty);
        $disk->put('user-profile-images/1/submissions/b.png', $png);
        $disk->put('user-profile-images/2/broken.jpg', 'definitely not an image');
        $disk->put('user-profile-images/2/notes.txt', 'ignored');

        $this->artisan('media:strip-profile-images', ['--dry-run' => true])
            ->expectsOutputToContain('2 profile images would be rewritten')
            ->assertFailed();
        $this->assertSame($dirty, $disk->get('user-profile-images/1/a.jpg'));
        $this->assertSame($png, $disk->get('user-profile-images/1/submissions/b.png'));

        $this->artisan('media:strip-profile-images')->expectsOutputToContain('2 profile images rewritten')->assertFailed();
        $this->assertCleanJpeg($disk->get('user-profile-images/1/a.jpg'));
        $this->assertStringNotContainsString('SECRET-GPS', $disk->get('user-profile-images/1/submissions/b.png'));
        $this->assertSame(IMAGETYPE_PNG, getimagesizefromstring($disk->get('user-profile-images/1/submissions/b.png'))[2]);
        $this->assertSame('definitely not an image', $disk->get('user-profile-images/2/broken.jpg'), 'unreadable originals are left untouched');
        $this->assertSame('ignored', $disk->get('user-profile-images/2/notes.txt'));

        $disk->delete('user-profile-images/2/broken.jpg');
        $this->artisan('media:strip-profile-images')->expectsOutputToContain('0 profile images rewritten')->assertSuccessful();
        $this->assertSame([], $this->mediaTempFiles());
    }

    // ---------------------------------------------------------------- F5 blocked members in comments

    public function test_comments_and_replies_hide_members_blocked_either_way_and_counts_match(): void
    {
        [$owner, $story] = $this->ownerWithStory();
        $viewer = $this->member('boy');
        $blockedByViewer = $this->member('boy');
        $blockedViewer = $this->member('boy');
        $friend = $this->member('boy');
        UserInteraction::query()->create(['user_id' => $viewer->id, 'target_user_id' => $blockedByViewer->id, 'type' => 'block']);
        UserInteraction::query()->create(['user_id' => $blockedViewer->id, 'target_user_id' => $viewer->id, 'type' => 'block']);

        $mine = $this->comment($story, $friend, 'friend comment');
        $theirs = $this->comment($story, $blockedByViewer, 'blocked by me');
        $their = $this->comment($story, $blockedViewer, 'blocked me');
        $this->comment($story, $owner, 'owner reply', $mine);
        $this->comment($story, $blockedByViewer, 'hidden reply 1', $mine);
        $this->comment($story, $blockedViewer, 'hidden reply 2', $mine);
        $this->comment($story, $friend, 'a reply under a hidden comment', $theirs);

        $list = $this->asMember($viewer)->getJson("/api/v1/home/stories/{$story->id}/comments")->assertOk();
        $this->assertSame([$mine->id], array_column($list->json('data.data'), 'id'));
        $this->assertSame(1, $list->json('data.data.0.reply_count'), 'the count only includes replies the viewer can see');

        $replies = $this->getJson("/api/v1/home/stories/{$story->id}/comments/{$mine->id}/replies")->assertOk();
        $this->assertSame(['owner reply'], array_column($replies->json('data.data'), 'body'));

        $this->getJson("/api/v1/home/stories/{$story->id}/comments/{$theirs->id}/replies")->assertNotFound();
        $this->getJson("/api/v1/home/stories/{$story->id}/comments/{$their->id}/replies")->assertNotFound();
        $this->postJson("/api/v1/home/stories/{$story->id}/comments/{$theirs->id}/replies", ['body' => 'hello'])->assertNotFound();

        // A member who blocked nobody still sees everything.
        $all = $this->asMember($this->member('boy'))->getJson("/api/v1/home/stories/{$story->id}/comments")->assertOk();
        $this->assertCount(3, $all->json('data.data'));
        $this->assertSame(3, collect($all->json('data.data'))->firstWhere('id', $mine->id)['reply_count']);
    }

    public function test_story_comment_count_in_the_feed_excludes_blocked_authors(): void
    {
        [, $story] = $this->ownerWithStory();
        $viewer = $this->member('boy');
        $blocked = $this->member('boy');
        $friend = $this->member('boy');
        UserInteraction::query()->create(['user_id' => $blocked->id, 'target_user_id' => $viewer->id, 'type' => 'block']);
        $this->comment($story, $friend, 'visible');
        $this->comment($story, $blocked, 'invisible');

        $this->asMember($viewer)->getJson('/api/v1/home/stories')->assertOk()->assertJsonPath('data.0.comment_count', 1);
        $this->asMember($this->member('boy'))->getJson('/api/v1/home/stories')->assertOk()->assertJsonPath('data.0.comment_count', 2);
    }

    public function test_home_embedded_story_comments_exclude_blocked_authors(): void
    {
        $viewer = $this->member('boy');
        $owner = $this->online('girl');
        $story = $this->storyRow($owner);
        $friend = $this->member('boy');
        $blocked = $this->member('boy');
        UserInteraction::query()->create(['user_id' => $viewer->id, 'target_user_id' => $blocked->id, 'type' => 'block']);
        $this->comment($story, $friend, 'visible');
        $this->comment($story, $blocked, 'invisible');

        $home = $this->asMember($viewer)->getJson('/api/v1/home')->assertOk();

        $this->assertSame(['visible'], array_column($home->json('stories.0.comments'), 'body'));
    }

    // ---------------------------------------------------------------- toasts

    public function test_interaction_toasts_describe_each_action(): void
    {
        $viewer = $this->member('boy');
        $target = $this->member('girl');
        $expected = [
            ['block', true, 'Member blocked', "You won't see each other anymore."],
            ['block', false, 'Member unblocked', 'You can see each other again.'],
            ['follow', true, 'Following', 'You are now following this member.'],
            ['follow', false, 'Unfollowed', 'You are no longer following this member.'],
            ['like', true, 'Like saved', 'Your like has been saved.'],
            ['like', false, 'Like removed', 'Your like has been removed.'],
            ['interest', true, 'Interest sent', 'Your interest has been sent.'],
            ['interest', false, 'Interest withdrawn', 'Your interest has been withdrawn.'],
        ];

        foreach ($expected as [$type, $active, $title, $message]) {
            $this->asMember($viewer)->putJson("/api/v1/home/interactions/{$target->id}", ['type' => $type, 'active' => $active])
                ->assertOk()
                ->assertJsonPath('toast.type', 'success')
                ->assertJsonPath('toast.title', $title)
                ->assertJsonPath('toast.message', $message);
        }
    }

    public function test_story_report_and_safety_unblock_toasts_have_human_titles(): void
    {
        [, $story] = $this->ownerWithStory();
        $reporter = $this->member('boy');
        $this->report($reporter, $story)->assertCreated()->assertJsonPath('toast.title', 'Report submitted');

        $blocked = $this->member('girl');
        UserInteraction::query()->create(['user_id' => $reporter->id, 'target_user_id' => $blocked->id, 'type' => 'block']);
        $this->asMember($reporter)->deleteJson("/api/v1/safety/blocked/{$blocked->id}")
            ->assertSuccessful()->assertJsonPath('toast.title', 'Member unblocked');
    }

    public function test_unmapped_routes_get_human_titles_instead_of_raw_action_names(): void
    {
        $cases = [
            ['POST', 'api.host.payout-account.store', 'Payout account saved'],
            ['DELETE', 'api.something.widgets.destroy', 'Widget removed'],
            ['PATCH', 'api.something.settings.update', 'Setting updated'],
            ['POST', 'api.something.invoices.send', 'Send invoice'],
            ['POST', '', 'Action completed'],
        ];
        foreach ($cases as [$method, $name, $title]) {
            $request = Request::create('/api/v1/example', $method);
            $route = new Route($method, '/api/v1/example', []);
            if ($name !== '') {
                $route->name($name);
            }
            $request->setRouteResolver(static fn () => $route);

            $toast = ApiActionToast::make($request, 200, []);

            $this->assertSame($title, $toast['title'], $name);
            $this->assertNotContains($toast['title'], ['Store', 'Destroy', 'Update']);
        }
    }

    public function test_silent_background_routes_do_not_toast_on_success(): void
    {
        [, $story] = $this->ownerWithStory();

        $this->asMember($this->member('boy'))->postJson("/api/v1/home/stories/{$story->id}/view")
            ->assertSuccessful()->assertJsonMissingPath('toast');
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

    /** @return list<User> */
    private function reporters(int $count): array
    {
        return array_map(fn () => $this->member('boy'), range(1, $count));
    }

    private function comment(Story $story, User $author, string $body, ?StoryComment $parent = null): StoryComment
    {
        $comment = new StoryComment(['story_id' => $story->id, 'user_id' => $author->id, 'body' => $body]);
        $comment->parent_id = $parent?->id;
        $comment->save();

        return $comment;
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
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    private function online(string $type): User
    {
        $user = $this->member($type);
        $user->forceFill(['presence_status' => 'online', 'profile_image_path' => 'profiles/x.jpg', 'video_call_enabled' => true])->save();

        return $user;
    }

    private function loginAdmin(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Story Admin',
            'email' => $roleSlug.'@story-round3.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }

    /** @return list<string> */
    private function mediaTempFiles(): array
    {
        $files = glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'luvzy-media-*') ?: [];
        sort($files);

        return $files;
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
        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes));
        $this->assertArrayNotHasKey('GPSLatitude', $exif ?: []);
        $this->assertArrayNotHasKey('Orientation', $exif ?: []);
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

    /** An mp4 with one video stream, one audio stream and an attached cover-art picture. */
    private function makeVideoWithCoverArt(): string
    {
        $cover = tempnam(sys_get_temp_dir(), 'story-cover-').'.jpg';
        file_put_contents($cover, $this->jpegWithGps(32, 32, 1));
        $path = tempnam(sys_get_temp_dir(), 'story-video-').'.mp4';
        $command = [
            $this->binary('ffmpeg'), '-v', 'error', '-y',
            '-f', 'lavfi', '-i', 'testsrc=duration=1:size=160x120:rate=10',
            '-f', 'lavfi', '-i', 'sine=duration=1',
            '-i', $cover,
            '-map', '0:v', '-map', '1:a', '-map', '2:v',
            '-c:v:0', 'libx264', '-c:a', 'aac', '-c:v:1', 'mjpeg', '-disposition:v:1', 'attached_pic',
            '-shortest', $path,
        ];
        $process = new Process($command);
        $process->setTimeout(60);
        $process->run();
        @unlink($cover);
        if (! $process->isSuccessful() || ! is_file($path) || filesize($path) === 0) {
            $this->markTestSkipped('ffmpeg cannot build a cover-art mp4 here: '.trim($process->getErrorOutput()));
        }
        $this->beforeApplicationDestroyed(static fn () => @unlink($path));

        return $path;
    }
}
