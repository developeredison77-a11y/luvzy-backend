<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\StoryReported;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\CommunityPost;
use App\Models\Interest;
use App\Models\Story;
use App\Models\StoryReport;
use App\Models\StoryStatusHistory;
use App\Models\User;
use App\Models\UserInteraction;
use App\Services\Stories\PhpUploadLimits;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Round 2 adversarial coverage: automatic hide after distinct reports, metadata stripping, block filters on the
 * /home lists and interactions, and the generic API 404 body.
 */
final class QaStoriesRound2Test extends TestCase
{
    use RefreshDatabase;

    private const JSON = ['Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(AdminAccessSeeder::class);
        config(['stories.auto_hide_report_threshold' => 3]);
    }

    // ------------------------------------------------------------ auto-hide after distinct reports

    public function test_two_reporters_do_not_hide_and_the_third_does(): void
    {
        [$owner, $story] = $this->girlStory();
        $boys = $this->boys(3);

        foreach (array_slice($boys, 0, 2) as $boy) {
            $this->report($boy, $story)->assertCreated();
        }
        $this->assertNull($story->fresh()->hidden_at);
        $this->assertSame(0, $this->autoHideHistory($story)->count());

        $this->report($boys[2], $story)->assertCreated();

        $fresh = $story->fresh();
        $this->assertNotNull($fresh->hidden_at);
        $this->assertNull($fresh->hidden_by);
        $this->assertStringContainsString('3 different members', (string) $fresh->hidden_reason);
        $this->assertSame(1, $this->autoHideHistory($story)->count());
        // Hidden, never deleted: the owner still opens it, other members get 404.
        $this->assertNull($fresh->deleted_at);
        $this->asMember($owner)->getJson("/api/v1/home/stories/{$story->id}")->assertOk();
        $this->asMember($boys[0])->getJson("/api/v1/home/stories/{$story->id}")->assertNotFound();
    }

    public function test_the_same_reporter_repeating_counts_once(): void
    {
        [, $story] = $this->girlStory();
        [$a, $b, $c] = $this->boys(3);

        $this->report($a, $story)->assertCreated();
        foreach (range(1, 4) as $_) {
            $this->report($a, $story)->assertOk()->assertJsonPath('duplicate', true);
        }
        $this->report($b, $story)->assertCreated();
        $this->assertSame(2, StoryReport::query()->count());
        $this->assertNull($story->fresh()->hidden_at);

        $this->report($c, $story)->assertCreated();
        $this->assertNotNull($story->fresh()->hidden_at);
    }

    public function test_duplicate_report_rows_from_one_member_still_count_as_one_member(): void
    {
        [, $story] = $this->girlStory();
        [$a, $b] = $this->boys(2);
        // Legacy/duplicated rows (different dedupe keys) must not inflate the number of distinct reporters.
        foreach (range(1, 5) as $i) {
            StoryReport::query()->create(['story_id' => $story->id, 'reporter_user_id' => $a->id, 'category' => 'spam', 'status' => 'open', 'priority' => 'normal', 'dedupe_key' => "dup-{$i}"]);
        }
        $this->report($b, $story)->assertCreated();
        $this->assertNull($story->fresh()->hidden_at);
    }

    public function test_dismissed_reports_are_excluded(): void
    {
        [, $story] = $this->girlStory();
        [$a, $b, $c] = $this->boys(3);
        $this->report($a, $story)->assertCreated();
        $this->report($b, $story)->assertCreated();
        StoryReport::query()->update(['status' => 'dismissed']);

        $this->report($c, $story)->assertCreated();

        $this->assertNull($story->fresh()->hidden_at, 'two dismissed + one open must not reach the threshold of 3');
    }

    public function test_reports_from_non_active_members_are_not_counted(): void
    {
        [, $story] = $this->girlStory();
        [$a, $b, $c] = $this->boys(3);
        $this->report($a, $story)->assertCreated();
        $this->report($b, $story)->assertCreated();
        $b->forceFill(['status' => 'suspended'])->save();

        $this->report($c, $story)->assertCreated();
        $this->assertNull($story->fresh()->hidden_at);

        $b->forceFill(['status' => 'active'])->save();
        $d = $this->boys(1)[0];
        $this->report($d, $story)->assertCreated();
        $this->assertNotNull($story->fresh()->hidden_at);
    }

    public function test_threshold_zero_disables_auto_hide(): void
    {
        config(['stories.auto_hide_report_threshold' => 0]);
        [, $story] = $this->girlStory();
        foreach ($this->boys(5) as $boy) {
            $this->report($boy, $story)->assertCreated();
        }
        $this->assertNull($story->fresh()->hidden_at);
        $this->assertSame(0, $this->autoHideHistory($story)->count());
    }

    public function test_negative_threshold_also_disables_auto_hide(): void
    {
        config(['stories.auto_hide_report_threshold' => -1]);
        [, $story] = $this->girlStory();
        foreach ($this->boys(4) as $boy) {
            $this->report($boy, $story)->assertCreated();
        }
        $this->assertNull($story->fresh()->hidden_at);
    }

    public function test_admin_reshow_stands_even_when_more_reports_arrive(): void
    {
        [, $story] = $this->girlStory();
        $boys = $this->boys(5);
        foreach (array_slice($boys, 0, 3) as $boy) {
            $this->report($boy, $story)->assertCreated();
        }
        $this->assertNotNull($story->fresh()->hidden_at);

        $this->loginAdmin();
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => false, 'reason' => 'Reviewed, fine'])->assertRedirect();
        $this->assertNull($story->fresh()->hidden_at);

        $this->report($boys[3], $story)->assertCreated();
        $this->report($boys[4], $story)->assertCreated();

        $this->assertNull($story->fresh()->hidden_at, 'the admin decision must not be overridden by the system');
        $this->assertSame(1, $this->autoHideHistory($story)->count());
    }

    public function test_an_admin_hidden_story_keeps_its_hider_and_is_not_rewritten(): void
    {
        [, $story] = $this->girlStory();
        $this->loginAdmin();
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => true, 'reason' => 'Manual hide'])->assertRedirect();
        $before = $story->fresh();
        $this->assertNotNull($before->hidden_by);

        // Members cannot report a hidden story at all (404), so the listener is fed directly.
        foreach ($this->boys(3) as $boy) {
            StoryReport::query()->create(['story_id' => $story->id, 'reporter_user_id' => $boy->id, 'category' => 'spam', 'status' => 'open', 'priority' => 'normal', 'dedupe_key' => 'k'.$boy->id]);
        }
        event(new StoryReported($story, StoryReport::query()->firstOrFail()));

        $after = $story->fresh();
        $this->assertSame($before->hidden_by, $after->hidden_by);
        $this->assertSame($before->hidden_reason, $after->hidden_reason);
        $this->assertSame(0, $this->autoHideHistory($story)->count());
    }

    // ------------------------------------------------------------ metadata stripping through the API

    public function test_story_jpeg_with_exif_gps_is_stored_without_app1_exif(): void
    {
        $owner = $this->member('girl');
        $upload = UploadedFile::fake()->createWithContent('photo.jpg', $this->jpegWithGps(60, 40, 1));
        $this->assertStringContainsString("Exif\0\0", (string) file_get_contents($upload->getPathname()));

        $response = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => $upload], self::JSON)->assertCreated();

        $story = Story::query()->findOrFail($response->json('data.id'));
        $bytes = Storage::disk('local')->get($story->media_path);
        $this->assertSame(IMAGETYPE_JPEG, getimagesizefromstring($bytes)[2]);
        $this->assertStringNotContainsString("Exif\0\0", $bytes);
        $this->assertStringNotContainsString("\xFF\xE1", $bytes, 'no APP1 marker (EXIF/XMP)');
        $this->assertSame(strlen($bytes), $story->media_size_bytes);
    }

    public function test_story_png_text_chunk_is_stripped(): void
    {
        $owner = $this->member('girl');
        $upload = UploadedFile::fake()->createWithContent('photo.png', $this->pngWithTextChunk('Comment', 'SECRET-GPS-12.34N'));

        $response = $this->asMember($owner)->post('/api/v1/home/stories', ['media' => $upload], self::JSON)->assertCreated();

        $bytes = Storage::disk('local')->get(Story::query()->findOrFail($response->json('data.id'))->media_path);
        $this->assertStringNotContainsString('SECRET-GPS', $bytes);
        $this->assertStringNotContainsString('tEXt', $bytes);
        $this->assertSame(IMAGETYPE_PNG, getimagesizefromstring($bytes)[2]);
    }

    public function test_profile_photo_exif_is_stripped(): void
    {
        $member = $this->member('girl');

        $this->asMember($member)->post('/api/v1/home/profile/photo', [
            'profile_image' => UploadedFile::fake()->createWithContent('me.jpg', $this->jpegWithGps(60, 60, 6)),
        ], self::JSON)->assertSuccessful();

        $fresh = $member->fresh();
        $path = $fresh->profile_image_path ?? $fresh->pending_profile_image_path;
        $this->assertNotNull($path);
        $bytes = Storage::disk('local')->get($path);
        $this->assertStringNotContainsString("Exif\0\0", $bytes);
        $this->assertSame(IMAGETYPE_JPEG, getimagesizefromstring($bytes)[2]);
    }

    public function test_corrupt_image_after_mime_check_is_422_with_nothing_stored_and_no_temp_files_left(): void
    {
        $owner = $this->member('girl');
        $before = $this->strippedTempFiles();
        // Valid PNG signature and IHDR (so MIME sniffing and getimagesize pass) with a garbage IDAT body.
        $ihdr = pack('N', 13).'IHDR'.pack('NNCCCCC', 8, 8, 8, 2, 0, 0, 0);
        $ihdr .= pack('N', crc32(substr($ihdr, 4)));
        $idat = 'IDAT'.str_repeat("\x07\x13", 20);
        $png = "\x89PNG\r\n\x1a\n".$ihdr.pack('N', 40).$idat.pack('N', crc32($idat)).pack('N', 0).'IEND'.pack('N', crc32('IEND'));

        $this->asMember($owner)->post('/api/v1/home/stories', [
            'media' => UploadedFile::fake()->createWithContent('bad.png', $png),
        ], self::JSON)->assertUnprocessable()->assertJsonValidationErrors('media');

        $this->assertSame(0, Story::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame($before, $this->strippedTempFiles(), 'leaked luvzy-media-* temp files');
    }

    public function test_corrupt_profile_photo_is_422_with_nothing_stored(): void
    {
        $member = $this->member('girl');
        $before = $this->strippedTempFiles();
        $truncated = substr($this->jpegWithGps(60, 60, 1), 0, 120);

        $this->asMember($member)->post('/api/v1/home/profile/photo', [
            'profile_image' => UploadedFile::fake()->createWithContent('me.jpg', $truncated),
        ], self::JSON)->assertUnprocessable();

        $this->assertNull($member->fresh()->profile_image_path);
        $this->assertNull($member->fresh()->pending_profile_image_path);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame($before, $this->strippedTempFiles());
    }

    public function test_successful_upload_leaves_no_stripper_temp_files(): void
    {
        $owner = $this->member('girl');
        $before = $this->strippedTempFiles();

        $this->asMember($owner)->post('/api/v1/home/stories', [
            'media' => UploadedFile::fake()->createWithContent('photo.jpg', $this->jpegWithGps(40, 40, 1)),
        ], self::JSON)->assertCreated();

        $this->assertSame($before, $this->strippedTempFiles());
    }

    // ------------------------------------------------------------ block filters

    /** @return array<string, array{bool}> */
    public static function blockDirections(): array
    {
        return ['viewer blocks member' => [true], 'member blocks viewer' => [false]];
    }

    #[DataProvider('blockDirections')]
    public function test_blocked_member_is_absent_from_every_home_list(bool $viewerBlocks): void
    {

        $viewer = $this->member('boy');
        $blocked = $this->member('girl');
        $other = $this->member('girl');
        foreach ([$blocked, $other] as $girl) {
            $girl->forceFill(['presence_status' => 'online', 'last_seen_at' => now(), 'profile_image_path' => 'user-profile-images/x.jpg', 'video_call_enabled' => true, 'audio_call_enabled' => true])->save();
            UserInteraction::query()->create(['user_id' => $viewer->id, 'target_user_id' => $girl->id, 'type' => 'like']);
            Interest::query()->create(['user_id' => $girl->id, 'target_user_id' => $viewer->id]);
            CommunityPost::query()->create(['user_id' => $girl->id, 'body' => 'post by '.$girl->id]);
        }
        $this->asMember($viewer);

        // Sanity: visible before the block.
        $home = $this->getJson('/api/v1/home')->assertOk();
        $this->assertEqualsCanonicalizing([$blocked->id, $other->id], collect($home->json('people'))->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$blocked->id, $other->id], collect($home->json('interested_people'))->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$blocked->id, $other->id], collect($home->json('posts'))->pluck('author.id')->all());

        UserInteraction::query()->create([
            'user_id' => ($viewerBlocks ? $viewer : $blocked)->id,
            'target_user_id' => ($viewerBlocks ? $blocked : $viewer)->id,
            'type' => 'block',
        ]);

        $home = $this->getJson('/api/v1/home')->assertOk();
        $label = $viewerBlocks ? 'viewer blocks' : 'viewer is blocked';
        $this->assertSame([$other->id], collect($home->json('people'))->pluck('id')->all(), "people ({$label})");
        $this->assertSame(1, $home->json('people_count'), "people_count ({$label})");
        $this->assertSame([$other->id], collect($home->json('interested_people'))->pluck('id')->all(), "interested_people ({$label})");
        $this->assertSame(1, $home->json('interest_count'), "interest_count ({$label})");
        $this->assertSame([$other->id], collect($home->json('posts'))->pluck('author.id')->all(), "posts ({$label})");

        $active = collect($this->getJson('/api/v1/home/active-profiles')->assertOk()->json('data'));
        $this->assertCount(1, $active, "active-profiles ({$label})");
        $this->assertSame(1, $this->getJson('/api/v1/home/active-profiles')->json('online_count'));

        $this->assertCount(1, $this->getJson('/api/v1/home/random-call-profiles')->assertOk()->json('data'), "random-call-profiles ({$label})");
        $favorites = collect($this->getJson('/api/v1/home/favorites')->assertOk()->json('data'));
        $this->assertCount(1, $favorites, "favorites ({$label})");

        $this->getJson("/api/v1/home/profiles/{$blocked->id}")->assertNotFound();
        $this->getJson("/api/v1/home/profiles/{$other->id}")->assertOk();

    }

    public function test_block_hides_the_blocked_member_in_the_member_blocked_by_perspective_of_their_own_lists(): void
    {
        // The blocked girl must not see the viewer either (symmetry from her side).
        $boy = $this->member('boy');
        $girl = $this->member('girl');
        $girl->forceFill(['presence_status' => 'online', 'last_seen_at' => now()])->save();
        $boy->forceFill(['presence_status' => 'online', 'last_seen_at' => now()])->save();
        UserInteraction::query()->create(['user_id' => $boy->id, 'target_user_id' => $girl->id, 'type' => 'block']);

        $this->asMember($girl);
        $this->assertSame([], collect($this->getJson('/api/v1/home')->json('people'))->pluck('id')->all());
        $this->assertSame([], $this->getJson('/api/v1/home/active-profiles')->json('data'));
        $this->getJson("/api/v1/home/profiles/{$boy->id}")->assertNotFound();
    }

    public function test_like_interest_follow_across_a_block_is_404_in_both_directions_but_undo_and_unblock_work(): void
    {
        $boy = $this->member('boy');
        $girl = $this->member('girl');
        $girl->forceFill(['presence_status' => 'online', 'last_seen_at' => now()])->save();

        foreach (['like', 'interest', 'follow'] as $type) {
            // Existing relationship made before the block.
            $this->asMember($boy)->putJson("/api/v1/home/interactions/{$girl->id}", ['type' => $type, 'active' => true])->assertOk();
        }
        UserInteraction::query()->create(['user_id' => $boy->id, 'target_user_id' => $girl->id, 'type' => 'block']);

        foreach ([[$boy, $girl], [$girl, $boy]] as [$actor, $target]) {
            foreach (['like', 'interest', 'follow'] as $type) {
                $this->asMember($actor)->putJson("/api/v1/home/interactions/{$target->id}", ['type' => $type, 'active' => true])
                    ->assertNotFound();
            }
        }

        // The reverse direction block as well.
        UserInteraction::query()->where('type', 'block')->delete();
        UserInteraction::query()->create(['user_id' => $girl->id, 'target_user_id' => $boy->id, 'type' => 'block']);
        foreach ([[$boy, $girl], [$girl, $boy]] as [$actor, $target]) {
            foreach (['like', 'interest', 'follow'] as $type) {
                $this->asMember($actor)->putJson("/api/v1/home/interactions/{$target->id}", ['type' => $type, 'active' => true])
                    ->assertNotFound();
            }
        }

        // Undoing always works (idempotent 200) across a block.
        foreach (['like', 'interest', 'follow'] as $type) {
            $this->asMember($boy)->putJson("/api/v1/home/interactions/{$girl->id}", ['type' => $type, 'active' => false])
                ->assertOk()->assertJsonPath('active', false);
        }
        $this->assertSame(0, UserInteraction::query()->where('user_id', $boy->id)->whereIn('type', ['like', 'follow'])->count());
        $this->assertSame(0, Interest::query()->where('user_id', $boy->id)->count());

        // Blocking across a block is allowed, and unblock works from the blocker's side.
        $this->asMember($boy)->putJson("/api/v1/home/interactions/{$girl->id}", ['type' => 'block', 'active' => true])->assertOk();
        $this->asMember($boy)->putJson("/api/v1/home/interactions/{$girl->id}", ['type' => 'block', 'active' => false])->assertOk();
        $this->assertSame(0, UserInteraction::query()->where('user_id', $boy->id)->where('type', 'block')->count());
        // The girl's own block of the boy remains, so he still cannot like her.
        $this->asMember($boy)->putJson("/api/v1/home/interactions/{$girl->id}", ['type' => 'like', 'active' => true])->assertNotFound();

        // Safety endpoint unblock works too.
        UserInteraction::query()->create(['user_id' => $boy->id, 'target_user_id' => $girl->id, 'type' => 'block']);
        $this->asMember($boy)->deleteJson("/api/v1/safety/blocked/{$girl->id}")->assertSuccessful();
        $this->assertSame(0, UserInteraction::query()->where('user_id', $boy->id)->where('type', 'block')->count());
    }

    #[DataProvider('blockDirections')]
    public function test_active_profile_like_and_interest_by_key_are_404_across_a_block_but_undo_works(bool $viewerBlocks): void
    {

        $boy = $this->member('boy');
        $girl = $this->member('girl');
        $girl->forceFill(['presence_status' => 'online', 'last_seen_at' => now()])->save();
        $key = $this->asMember($boy)->getJson('/api/v1/home/active-profiles')->assertOk()->json('data.0.profile_key');
        $this->assertNotNull($key);
        $this->putJson("/api/v1/home/active-profiles/{$key}/like", ['active' => true])->assertOk();
        $this->putJson("/api/v1/home/active-profiles/{$key}/interest", ['active' => true])->assertOk();

        UserInteraction::query()->create([
            'user_id' => ($viewerBlocks ? $boy : $girl)->id,
            'target_user_id' => ($viewerBlocks ? $girl : $boy)->id,
            'type' => 'block',
        ]);

        $this->putJson("/api/v1/home/active-profiles/{$key}/like", ['active' => true])->assertNotFound();
        $this->putJson("/api/v1/home/active-profiles/{$key}/interest", ['active' => true])->assertNotFound();
        $this->putJson("/api/v1/home/active-profiles/{$key}/like", ['active' => false])->assertOk();
        $this->putJson("/api/v1/home/active-profiles/{$key}/interest", ['active' => false])->assertOk();
        $this->get("/api/v1/home/active-profiles/{$key}/photo")->assertNotFound();

    }

    public function test_favorites_expose_id_null_and_can_open_false_when_profile_cannot_be_opened(): void
    {
        $viewer = $this->member('boy');
        $girl = $this->member('girl');
        $girl->forceFill(['presence_status' => 'online', 'last_seen_at' => now()])->save();
        UserInteraction::query()->create(['user_id' => $viewer->id, 'target_user_id' => $girl->id, 'type' => 'like']);

        $row = $this->asMember($viewer)->getJson('/api/v1/home/favorites')->assertOk()->json('data.0');
        $this->assertTrue($row['can_open']);
        $this->assertSame($girl->id, $row['id']);
        $this->getJson("/api/v1/home/profiles/{$row['id']}")->assertOk();

        // The girl loses her city: she stays a favorite but cannot be opened.
        $girl->profile->forceFill(['city' => null])->save();
        $row = $this->getJson('/api/v1/home/favorites')->assertOk()->json('data.0');
        if ($row !== null) {
            $this->assertFalse($row['can_open']);
            $this->assertNull($row['id']);
            $this->getJson("/api/v1/home/profiles/{$girl->id}")->assertNotFound();
        }
    }

    // ------------------------------------------------------------ generic API 404

    public function test_unknown_story_profile_and_route_share_one_generic_404_body(): void
    {
        $member = $this->member('boy');
        $this->asMember($member);

        $bodies = [
            'story show' => $this->getJson('/api/v1/home/stories/999999'),
            'story media' => $this->getJson('/api/v1/home/stories/999999/media'),
            'story report' => $this->postJson('/api/v1/home/stories/999999/reports', ['category' => 'spam']),
            'profile' => $this->getJson('/api/v1/home/profiles/999999'),
            'unknown route' => $this->getJson('/api/v1/definitely-not-a-route'),
            'unknown nested' => $this->getJson('/api/v1/home/nope/123'),
            'bad profile key' => $this->getJson('/api/v1/home/active-profiles/@@@/photo'),
        ];
        foreach ($bodies as $label => $response) {
            $response->assertNotFound();
            $this->assertSame('Not found.', $response->json('message'), $label);
            $this->assertStringNotContainsString('App\\Models', $response->getContent(), $label);
            $this->assertStringNotContainsString('could not be found', $response->getContent(), $label);
        }
    }

    public function test_unauthenticated_unknown_api_route_is_generic_404_and_unauthenticated_known_route_is_401(): void
    {
        $this->getJson('/api/v1/definitely-not-a-route')->assertNotFound()->assertJsonPath('message', 'Not found.');
        $this->getJson('/api/v1/home')->assertUnauthorized();
    }

    public function test_explicit_404_messages_are_preserved(): void
    {
        config(['agora.app_id' => '970CA35de60c44645bbae8a215061b33', 'agora.app_certificate' => '5CFd2fd1755d40ecb72977518be15d3b']);
        $boy = $this->member('boy');
        Sanctum::actingAs($boy, ['*']); // calls are app-only: a session would get calls_app_only first

        $this->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => 9_999_999, 'idempotency_key' => 'r2-probe-000001'])
            ->assertNotFound()->assertJsonPath('message', 'This member is not available for calls.');
    }

    public function test_non_api_unknown_routes_are_not_given_the_json_generic_body(): void
    {
        $response = $this->get('/definitely-not-a-route');
        $response->assertNotFound();
        $this->assertStringNotContainsString('{"message":"Not found."}', (string) $response->getContent());
    }

    // ------------------------------------------------------------ PhpUploadLimits overflow clamp

    public function test_php_upload_limits_clamp_overflow_and_keep_normal_values(): void
    {
        $limits = new PhpUploadLimits;
        $this->assertSame(PHP_INT_MAX, $limits->parse('99999999999G'));
        $this->assertSame(PHP_INT_MAX, $limits->parse('9223372036854775807K'));
        $this->assertSame(PHP_INT_MAX, $limits->parse('9223372036854775807'));
        $this->assertSame(2 * 1024 ** 2, $limits->parse('2M'));
        $this->assertSame(1024 ** 3, $limits->parse('1G'));
        $this->assertSame(512 * 1024, $limits->parse('512K'));
        $this->assertNull($limits->parse('-1'));
        $this->assertNull($limits->parse('0'));
        $this->assertNull($limits->parse('banana'));
        $this->assertNull($limits->parse(false));
        $this->assertNull($limits->parse(''));
        $this->assertIsInt($limits->parse('99999999999999999999G'));
    }

    // ------------------------------------------------------------ helpers

    private function asMember(User $user): static
    {
        Auth::forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function report(User $reporter, Story $story): TestResponse
    {
        return $this->asMember($reporter)->postJson("/api/v1/home/stories/{$story->id}/reports", ['category' => 'spam']);
    }

    private function autoHideHistory(Story $story): Builder
    {
        return StoryStatusHistory::query()->where('story_id', $story->id)->whereNull('admin_user_id')->where('to_status', 'hidden');
    }

    /** @return list<string> */
    private function strippedTempFiles(): array
    {
        $files = glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'luvzy-media-*') ?: [];
        sort($files);

        return $files;
    }

    /** @return array{User, Story} */
    private function girlStory(): array
    {
        $owner = $this->member('girl');
        $path = UploadedFile::fake()->image('story.jpg')->store('website/stories', 'local');
        $story = Story::query()->create([
            'user_id' => $owner->id,
            'media_type' => 'image',
            'media_path' => $path,
            'status' => 'approved',
            'approved_at' => now()->subHour(),
            'published_at' => now()->subHour(),
            'expires_at' => now()->addDay(),
        ]);

        return [$owner, $story];
    }

    /** @return list<User> */
    private function boys(int $count): array
    {
        return array_map(fn () => $this->member('boy'), range(1, $count));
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

    private function loginAdmin(): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Qa Admin',
            'email' => 'r2-admin@qa-stories.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'content-moderator')->value('id'));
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
}
