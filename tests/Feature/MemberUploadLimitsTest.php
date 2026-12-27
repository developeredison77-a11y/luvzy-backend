<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Story;
use App\Models\StorySetting;
use App\Models\User;
use App\Services\Media\GifInspector;
use App\Services\Media\ImageFormatSupport;
use App\Services\Media\MediaMetadataStripper;
use App\Services\Stories\PhpUploadLimits;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Photo and video limits and formats come from the backend settings and are published identically to every client. */
final class MemberUploadLimitsTest extends TestCase
{
    use RefreshDatabase;

    private const JSON = ['Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(AdminAccessSeeder::class);
        $this->fakePhpLimits(null, null);
        $this->fakeFormats(false);
        StorySetting::current()->forceFill(['max_image_size_kb' => 10240, 'max_video_size_kb' => 40960])->save();
    }

    public function test_both_endpoints_publish_the_same_upload_limits_with_the_configured_sizes(): void
    {
        $member = $this->member();

        $stories = $this->asMember($member)->getJson('/api/v1/home/stories/settings')->assertOk()->json('upload_limits');
        $photo = $this->asMember($member)->getJson('/api/v1/home/profile/photo/status')->assertOk()->json('upload_limits');
        $mobile = $this->asMember($member)->getJson('/api/mobile/v1/home/profile/photo/status')->assertOk()->json('upload_limits');

        $this->assertSame($stories, $photo);
        $this->assertSame($stories, $mobile);
        $this->assertSame([
            'max_image_bytes' => 10 * 1024 * 1024,
            'max_video_bytes' => 40 * 1024 * 1024,
            'max_video_seconds' => (int) StorySetting::current()->max_video_duration_seconds,
            'image_types' => ['image/jpeg', 'image/png', 'image/webp', 'image/gif'],
            'image_extensions' => ['jpg', 'jpeg', 'png', 'webp', 'gif'],
            'video_types' => ['video/mp4', 'video/webm'],
            'video_extensions' => ['mp4', 'webm'],
        ], $stories);
        $flat = $this->asMember($member)->getJson('/api/v1/home/stories/settings')->json();
        $this->assertSame($flat['max_image_bytes'], $stories['max_image_bytes']);
        $this->assertSame($flat['max_video_bytes'], $stories['max_video_bytes']);
    }

    public function test_heic_and_heif_are_advertised_only_when_the_server_can_decode_them(): void
    {
        $member = $this->member();
        $this->fakeFormats(true);

        $limits = $this->asMember($member)->getJson('/api/v1/home/profile/photo/status')->assertOk()->json('upload_limits');

        $this->assertSame(['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/heic', 'image/heif'], $limits['image_types']);
        $this->assertSame(['jpg', 'jpeg', 'png', 'webp', 'gif', 'heic', 'heif'], $limits['image_extensions']);
        $this->assertSame($limits, $this->asMember($member)->getJson('/api/v1/home/stories/settings')->json('upload_limits'));
    }

    public function test_php_limits_cap_the_photo_limit_on_both_endpoints_and_the_422_names_it(): void
    {
        $this->fakePhpLimits(1024 * 1024, 4 * 1024 * 1024);
        $member = $this->member();

        $this->assertSame(1048576, $this->asMember($member)->getJson('/api/v1/home/stories/settings')->json('upload_limits.max_image_bytes'));
        $this->assertSame(1048576, $this->asMember($member)->getJson('/api/v1/home/profile/photo/status')->json('upload_limits.max_image_bytes'));

        $response = $this->asMember($member)->post('/api/v1/home/profile/photo', [
            'profile_image' => UploadedFile::fake()->image('big.jpg', 200, 200)->size(1200),
        ], self::JSON)->assertStatus(422)->assertJsonValidationErrors('profile_image');
        $this->assertStringContainsString('1 MB', $response->json('errors.profile_image.0'));
    }

    public function test_a_six_megabyte_profile_photo_is_accepted_now_that_the_five_megabyte_cap_is_gone(): void
    {
        $member = $this->member();

        $this->asMember($member)->post('/api/v1/home/profile/photo', [
            'profile_image' => UploadedFile::fake()->image('six.jpg', 300, 300)->size(6144),
        ], self::JSON)->assertSuccessful();

        $this->assertNotEmpty(Storage::disk('local')->allFiles('user-profile-images'));
    }

    public function test_an_eleven_megabyte_profile_photo_is_refused_with_the_configured_limit(): void
    {
        $member = $this->member();

        $response = $this->asMember($member)->post('/api/v1/home/profile/photo', [
            'profile_image' => UploadedFile::fake()->image('huge.jpg', 300, 300)->size(11264),
        ], self::JSON)->assertStatus(422);

        $this->assertSame('Photos can be up to 10 MB.', $response->json('errors.profile_image.0'));
        $this->assertSame([], Storage::disk('local')->allFiles('user-profile-images'));
    }

    public function test_heic_is_refused_with_a_type_error_when_the_server_cannot_decode_it(): void
    {
        $member = $this->member();
        $heic = "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic";

        $story = $this->asMember($member)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->createWithContent('x.heic', $heic)], self::JSON)
            ->assertStatus(422)->assertJsonValidationErrors('media');
        $this->assertStringContainsString('jpg, jpeg, png, webp, gif', $story->json('errors.media.0'));
        $this->asMember($member)->post('/api/v1/home/profile/photo', ['profile_image' => UploadedFile::fake()->createWithContent('x.heic', $heic)], self::JSON)
            ->assertStatus(422)->assertJsonValidationErrors('profile_image');

        $this->assertSame(0, Story::withTrashed()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('website/stories'));
        $this->assertSame([], Storage::disk('local')->allFiles('user-profile-images'));
    }

    public function test_heic_advertised_without_imagick_is_refused_and_nothing_is_stored(): void
    {
        $this->fakeFormats(true);
        $this->app->instance(MediaMetadataStripper::class, new MediaMetadataStripper('gd'));
        $member = $this->member();
        $heic = "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic";

        $this->asMember($member)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->createWithContent('x.heic', $heic)], self::JSON)
            ->assertStatus(422)->assertJsonPath('errors.media.0', __('errors.media.image_unprocessable'));
        $this->asMember($member)->post('/api/v1/home/profile/photo', ['profile_image' => UploadedFile::fake()->createWithContent('x.heic', $heic)], self::JSON)
            ->assertStatus(422)->assertJsonPath('errors.profile_image.0', __('errors.media.image_unprocessable'));

        $this->assertSame(0, Story::withTrashed()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('website/stories'));
        $this->assertSame([], Storage::disk('local')->allFiles('user-profile-images'));
    }

    public function test_gif_is_kept_as_gif_and_its_comment_block_is_stripped_for_stories_and_profile_photos(): void
    {
        if (! extension_loaded('gd') || ! function_exists('imagegif')) {
            $this->markTestSkipped('GD with GIF support is not installed.');
        }
        $member = $this->member();

        $this->asMember($member)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->createWithContent('a.gif', $this->gifWithComment('SECRET-GPS'))], self::JSON)->assertCreated();
        $story = Story::query()->firstOrFail();
        $this->assertStringEndsWith('.gif', $story->media_path);
        $this->assertCleanGif(Storage::disk('local')->get($story->media_path));

        $this->asMember($member)->post('/api/v1/home/profile/photo', ['profile_image' => UploadedFile::fake()->createWithContent('a.gif', $this->gifWithComment('SECRET-GPS'))], self::JSON)->assertSuccessful();
        $fresh = $member->fresh();
        $path = $fresh->profile_image_path ?? $fresh->pending_profile_image_path;
        $this->assertIsString($path);
        $this->assertStringEndsWith('.gif', $path);
        $this->assertCleanGif(Storage::disk('local')->get($path));
    }

    public function test_a_png_wider_than_4096_pixels_is_refused_on_both_endpoints(): void
    {
        $member = $this->member();
        $this->asMember($member)->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('wide.png', 4097, 1)], self::JSON)
            ->assertStatus(422)->assertJsonValidationErrors('media');
        $this->asMember($member)->post('/api/v1/home/profile/photo', ['profile_image' => UploadedFile::fake()->image('wide.png', 4097, 1)], self::JSON)
            ->assertStatus(422)->assertJsonValidationErrors('profile_image');
    }

    public function test_a_profile_upload_rejected_by_php_answers_with_the_too_large_text_not_required(): void
    {
        $member = $this->member();
        $failed = new UploadedFile('', 'big.jpg', 'image/jpeg', UPLOAD_ERR_INI_SIZE, true);

        $response = $this->asMember($member)->post('/api/v1/home/profile/photo', ['profile_image' => $failed], self::JSON)
            ->assertStatus(422);

        $this->assertSame(__('validation.profile_upload.uploaded', ['size' => '10 MB']), $response->json('errors.profile_image.0'));
    }

    public function test_an_svg_story_is_refused_by_type_without_any_imagick_probe(): void
    {
        $probe = $this->recordDimensionCalls();
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>';

        $this->asMember($this->member())->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->createWithContent('x.svg', $svg)->mimeType('image/svg+xml')], self::JSON)
            ->assertStatus(422)->assertJsonValidationErrors('media');

        $this->assertSame([], $probe->calls);
        $this->assertSame(0, Story::withTrashed()->count());
    }

    public function test_a_gif_with_more_frames_than_the_cap_is_refused_without_coalescing(): void
    {
        $this->requireImagick();
        $path = $this->craftGif(4096, 4096, array_fill(0, 301, [1, 1, 0, 0]));

        $this->assertStripperRefuses($path);
    }

    public function test_a_gif_frame_larger_than_its_screen_is_refused(): void
    {
        $this->requireImagick();
        $path = $this->craftGif(8, 8, [[60000, 60000, 0, 0]]);

        $this->assertStripperRefuses($path);
    }

    public function test_a_transparent_animated_gif_keeps_its_frames(): void
    {
        $this->requireImagick();
        $path = tempnam(sys_get_temp_dir(), 'luvzy-test-');
        $gif = new \Imagick;
        foreach ([0, 1, 2] as $i) {
            $frame = new \Imagick;
            $frame->newImage(16, 16, new \ImagickPixel('none'));
            $draw = new \ImagickDraw;
            $draw->setFillColor(new \ImagickPixel('red'));
            $draw->rectangle($i * 4, 0, $i * 4 + 3, 3);
            $frame->drawImage($draw);
            $frame->setImageFormat('gif');
            $frame->setImageDelay(10);
            $frame->setImageDispose(2);
            $gif->addImage($frame);
        }
        $gif->writeImages('gif:'.$path, true);

        $stripped = (new MediaMetadataStripper('imagick'))->image($path);
        $out = new \Imagick;
        $out->readImage('gif:'.$stripped->path);
        $this->assertSame(3, $out->getNumberImages());
        @unlink($path);
        @unlink($stripped->path);
    }

    public function test_the_block_walker_refuses_a_hundred_thousand_frames_quickly_before_any_decoder(): void
    {
        $path = $this->craftGif(1, 1, array_fill(0, 100_000, [1, 1, 0, 0]));
        $started = microtime(true);

        $result = GifInspector::inspect($path, 300);
        $refused = null;
        try {
            (new MediaMetadataStripper('gd'))->image($path);
        } catch (ValidationException $exception) {
            $refused = $exception->errors()['media'] ?? null;
        }
        @unlink($path);

        $this->assertSame(301, $result['frames']);
        $this->assertSame([__('errors.media.image_unprocessable')], $refused);
        $this->assertLessThan(3.0, microtime(true) - $started);
    }

    public function test_the_block_walker_counts_frames_and_flags_frames_outside_the_screen(): void
    {
        $three = $this->craftGif(1, 1, array_fill(0, 3, [1, 1, 0, 0]));
        $limit = $this->craftGif(1, 1, array_fill(0, 301, [1, 1, 0, 0]));
        $outside = $this->craftGif(1, 1, [[1, 1, 0, 0], [5, 5, 0, 0]]);
        $offset = $this->craftGif(4, 4, [[2, 2, 3, 0]]);
        $truncated = $this->craftGif(1, 1, array_fill(0, 3, [1, 1, 0, 0]));
        file_put_contents($truncated, substr((string) file_get_contents($truncated), 0, -9));

        $this->assertSame(['frames' => 3, 'outside' => false], GifInspector::inspect($three, 300));
        $this->assertSame(301, GifInspector::inspect($limit, 300)['frames']);
        $this->assertTrue(GifInspector::inspect($outside, 300)['outside']);
        $this->assertTrue(GifInspector::inspect($offset, 300)['outside']);
        $this->assertNull(GifInspector::inspect($truncated, 300));
        array_map('unlink', [$three, $limit, $outside, $offset, $truncated]);
    }

    public function test_the_gd_path_refuses_oversize_frames_301_frames_and_truncated_files(): void
    {
        $cases = [
            $this->craftGif(1, 1, [[40, 40, 0, 0]]),
            $this->craftGif(1, 1, array_fill(0, 301, [1, 1, 0, 0])),
        ];
        $truncated = $this->craftGif(1, 1, array_fill(0, 3, [1, 1, 0, 0]));
        file_put_contents($truncated, substr((string) file_get_contents($truncated), 0, -9));
        $cases[] = $truncated;

        foreach ($cases as $path) {
            try {
                (new MediaMetadataStripper('gd'))->image($path);
                $this->fail('The crafted GIF was accepted.');
            } catch (ValidationException $exception) {
                $this->assertSame([__('errors.media.image_unprocessable')], $exception->errors()['media']);
            } finally {
                @unlink($path);
            }
        }
    }

    public function test_an_animated_three_frame_gif_on_the_gd_path_is_stored_as_a_gif(): void
    {
        if (! extension_loaded('gd') || ! function_exists('imagegif')) {
            $this->markTestSkipped('GD with GIF support is not installed.');
        }
        $path = $this->craftGif(1, 1, array_fill(0, 3, [1, 1, 0, 0]));

        $stripped = (new MediaMetadataStripper('gd'))->image($path);

        $this->assertSame('gif', $stripped->extension);
        $this->assertSame(IMAGETYPE_GIF, getimagesize($stripped->path)[2]);
        @unlink($path);
        @unlink($stripped->path);
    }

    private function requireImagick(): void
    {
        if (! extension_loaded('imagick')) {
            $this->markTestSkipped('Imagick is not installed.');
        }
    }

    private function assertStripperRefuses(string $path): void
    {
        try {
            (new MediaMetadataStripper('imagick'))->image($path);
            $this->fail('The crafted GIF was accepted.');
        } catch (ValidationException $exception) {
            $this->assertSame([__('errors.media.image_unprocessable')], $exception->errors()['media']);
        } finally {
            @unlink($path);
        }
    }

    /**
     * A minimal GIF with a logical screen and frames of [width, height, left, top], each a single transparent pixel
     * row repeated by LZW-free minimal data (min code size 2, one clear + end code per frame).
     *
     * @param  list<array{int, int, int, int}>  $frames
     */
    private function craftGif(int $screenWidth, int $screenHeight, array $frames): string
    {
        $bytes = 'GIF89a'.pack('vv', $screenWidth, $screenHeight)."\x80\x00\x00\x00\x00\x00\xFF\xFF\xFF";
        foreach ($frames as [$width, $height, $left, $top]) {
            $bytes .= "\x2C".pack('vvvv', $left, $top, $width, $height)."\x00\x02\x02\x44\x01\x00";
        }
        $path = tempnam(sys_get_temp_dir(), 'luvzy-test-');
        file_put_contents($path, $bytes.';');

        return $path;
    }

    private function recordDimensionCalls(): object
    {
        $probe = new class extends ImageFormatSupport
        {
            /** @var list<string> */
            public array $calls = [];

            public function dimensions(string $path): ?array
            {
                $this->calls[] = $path;

                return parent::dimensions($path);
            }
        };
        $this->app->instance(ImageFormatSupport::class, $probe);

        return $probe;
    }

    private function assertCleanGif(string $bytes): void
    {
        $this->assertSame(IMAGETYPE_GIF, getimagesizefromstring($bytes)[2]);
        $this->assertStringNotContainsString('SECRET-GPS', $bytes);
    }

    private function gifWithComment(string $comment): string
    {
        $image = imagecreatetruecolor(8, 8);
        ob_start();
        imagegif($image);
        $gif = (string) ob_get_clean();

        // A comment extension block (21 FE, length, text, 00) is legal between the header and the trailer.
        return substr($gif, 0, -1)."\x21\xFE".chr(strlen($comment)).$comment."\x00".';';
    }

    private function member(): User
    {
        $user = User::factory()->acceptedHostTermsIf(true)->create(['status' => 'active', 'is_verified' => true]);
        $user->profile()->create(['account_type' => 'girl', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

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

    private function fakeFormats(bool $heic): void
    {
        $this->app->instance(ImageFormatSupport::class, new class($heic) extends ImageFormatSupport
        {
            public function __construct(private readonly bool $heic) {}

            public function heicSupported(): bool
            {
                return $this->heic;
            }

            public function dimensions(string $path): ?array
            {
                return parent::dimensions($path) ?? ($this->heic ? [64, 64] : null);
            }
        });
    }
}
