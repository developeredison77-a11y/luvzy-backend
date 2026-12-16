<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\StorySetting;
use App\Models\User;
use App\Services\ProfileImageSubmissionService;
use App\Support\MemberPhoto;
use App\Support\MemberPhotoVariants;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** `?size=card|thumb` serves small WebP copies of member photos; the original stays the default. */
final class MemberPhotoVariantsTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private const ADMIN_PASSWORD = 'correct-horse-battery-staple';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed(AdminAccessSeeder::class);
        $this->seed(HostCallPlanSeeder::class);
        $this->bootCallFixtures();
        Storage::fake('local');
    }

    public function test_a_variant_is_a_smaller_webp_and_unknown_sizes_serve_the_original(): void
    {
        [$girl, $boy, $path] = $this->girlWithPhoto(1000, 1500);
        $original = Storage::disk('local')->get($path);
        $this->actingAs($boy);

        foreach (['card' => 480, 'thumb' => 240] as $size => $width) {
            $response = $this->get('/api/v1/home/profiles/'.$girl->id.'/photo?size='.$size)->assertOk();
            $this->assertSame('image/webp', $response->headers->get('Content-Type'));
            $bytes = $response->streamedContent();
            $info = getimagesizefromstring($bytes);
            $this->assertSame(IMAGETYPE_WEBP, $info[2]);
            $this->assertSame($width, $info[0]);
            $this->assertSame((int) round(1500 * $width / 1000), $info[1], 'aspect ratio is kept');
            $this->assertLessThan(strlen($original), strlen($bytes));
            Storage::disk('local')->assertExists(MemberPhotoVariants::pathFor($path, $size));
        }

        foreach (['', '?size=huge', '?size=../../x', '?size[]=card', '?size=CARD'] as $query) {
            $plain = $this->get('/api/v1/home/profiles/'.$girl->id.'/photo'.$query)->assertOk();
            $this->assertSame($original, $plain->streamedContent(), $query);
        }
    }

    public function test_a_variant_never_upscales_a_small_original(): void
    {
        [$girl, $boy, $path] = $this->girlWithPhoto(200, 300);
        $this->actingAs($boy);

        $bytes = $this->get('/api/v1/home/profiles/'.$girl->id.'/photo?size=card')->assertOk()->streamedContent();

        $this->assertSame(Storage::disk('local')->get($path), $bytes);
        Storage::disk('local')->assertMissing(MemberPhotoVariants::pathFor($path, 'card'));
    }

    public function test_a_4096_square_original_gets_variants(): void
    {
        [$girl, $boy, $path] = $this->girlWithPhoto(4096, 4096);
        $this->actingAs($boy);

        $info = getimagesizefromstring($this->get('/api/v1/home/profiles/'.$girl->id.'/photo?size=thumb')->assertOk()->streamedContent());

        $this->assertSame(240, $info[0]);
        $this->assertSame(240, $info[1]);
    }

    public function test_variants_use_the_same_cache_headers_keyed_on_the_original_version(): void
    {
        [$girl, $boy, $path] = $this->girlWithPhoto(1000, 1500);
        $version = MemberPhoto::version($path);
        $this->actingAs($boy);

        $versioned = $this->get('/api/v1/home/profiles/'.$girl->id.'/photo?size=card&v='.$version)->assertOk();
        $this->assertSame('immutable, max-age=31536000, private', $versioned->headers->get('Cache-Control'));

        foreach (['?size=card', '?size=card&v=stale0000000'] as $query) {
            $plain = $this->get('/api/v1/home/profiles/'.$girl->id.'/photo'.$query)->assertOk();
            $this->assertSame('no-cache, private', $plain->headers->get('Cache-Control'), $query);
            $this->assertSame($versioned->headers->get('ETag'), $plain->headers->get('ETag'));
            $this->assertNotNull($plain->headers->get('Last-Modified'));
        }

        $original = $this->get('/api/v1/home/profiles/'.$girl->id.'/photo?v='.$version)->assertOk();
        $this->assertNotSame($original->headers->get('ETag'), $versioned->headers->get('ETag'));
    }

    public function test_a_variant_revalidates_with_304(): void
    {
        [$girl, $boy] = $this->girlWithPhoto(1000, 1500);
        $this->actingAs($boy);
        $etag = (string) $this->get('/api/v1/home/profiles/'.$girl->id.'/photo?size=thumb')->assertOk()->headers->get('ETag');

        $this->get('/api/v1/home/profiles/'.$girl->id.'/photo?size=thumb', ['If-None-Match' => $etag])->assertStatus(304);
        // The original's validator is a different one: a thumb ETag does not revalidate the full-size image.
        $this->get('/api/v1/home/profiles/'.$girl->id.'/photo', ['If-None-Match' => $etag])->assertOk();
    }

    public function test_the_mobile_path_serves_variants_too(): void
    {
        [$girl, $boy] = $this->girlWithPhoto(1000, 1500);
        $this->actingAs($boy);

        $response = $this->get('/api/mobile/v1/home/profiles/'.$girl->id.'/photo?size=card')->assertOk();

        $this->assertSame('image/webp', $response->headers->get('Content-Type'));
        $this->assertSame(480, getimagesizefromstring($response->streamedContent())[0]);
    }

    public function test_a_failed_generation_logs_a_warning_once_and_serves_the_original(): void
    {
        $girl = $this->girl();
        $boy = $this->boy(1000);
        $path = 'user-profile-images/'.$girl->id.'/submissions/broken.jpg';
        Storage::disk('local')->put($path, 'this is not an image');
        $girl->forceFill(['profile_image_path' => $path])->save();
        $this->actingAs($boy);
        Log::spy();

        for ($i = 0; $i < 2; $i++) {
            $this->assertSame('this is not an image', $this->get('/api/v1/home/profiles/'.$girl->id.'/photo?size=card')->assertOk()->streamedContent());
        }

        Log::shouldHaveReceived('warning')->once();
        Storage::disk('local')->assertMissing(MemberPhotoVariants::pathFor($path, 'card'));
    }

    public function test_a_held_lock_serves_the_original_without_generating(): void
    {
        [$girl, $boy, $path] = $this->girlWithPhoto(1000, 1500);
        $this->actingAs($boy);
        $lock = Cache::lock('member-photo-variant:'.$this->hash($path).':card', 30);
        $this->assertTrue($lock->get());

        $bytes = $this->get('/api/v1/home/profiles/'.$girl->id.'/photo?size=card')->assertOk()->streamedContent();
        $lock->release();

        $this->assertSame(Storage::disk('local')->get($path), $bytes);
        Storage::disk('local')->assertMissing(MemberPhotoVariants::pathFor($path, 'card'));
        $this->get('/api/v1/home/profiles/'.$girl->id.'/photo?size=card')->assertOk();
        Storage::disk('local')->assertExists(MemberPhotoVariants::pathFor($path, 'card'));
    }

    public function test_a_failure_marker_blocks_only_its_own_variant(): void
    {
        [$girl, $boy, $path] = $this->girlWithPhoto(1000, 1500);
        $this->actingAs($boy);
        Cache::put('member-photo-variant-failed:'.$this->hash($path).':card', 1, 3600);

        $card = $this->get('/api/v1/home/profiles/'.$girl->id.'/photo?size=card')->assertOk();
        $this->assertSame(Storage::disk('local')->get($path), $card->streamedContent());
        Storage::disk('local')->assertMissing(MemberPhotoVariants::pathFor($path, 'card'));

        $thumb = $this->get('/api/v1/home/profiles/'.$girl->id.'/photo?size=thumb')->assertOk();
        $this->assertSame('image/webp', $thumb->headers->get('Content-Type'));
    }

    public function test_a_failure_leaves_a_marker_and_success_leaves_none(): void
    {
        [$girl, $boy, $path] = $this->girlWithPhoto(1000, 1500);
        $this->actingAs($boy);
        $this->get('/api/v1/home/profiles/'.$girl->id.'/photo?size=card')->assertOk();
        $this->assertFalse(Cache::has('member-photo-variant-failed:'.$this->hash($path).':card'));

        $broken = 'user-profile-images/'.$girl->id.'/submissions/broken.jpg';
        Storage::disk('local')->put($broken, 'nope');
        $this->assertSame(MemberPhotoVariants::FAILED, MemberPhotoVariants::build($broken, 'card'));
        $this->assertTrue(Cache::has('member-photo-variant-failed:'.$this->hash($broken).':card'));
        $this->assertFalse(Cache::has('member-photo-variant-failed:'.$this->hash($broken).':thumb'));
    }

    public function test_a_small_original_is_remembered_per_path_and_variant(): void
    {
        [$girl, $boy, $path] = $this->girlWithPhoto(300, 400);
        $this->actingAs($boy);

        $this->get('/api/v1/home/profiles/'.$girl->id.'/photo?size=card')->assertOk();
        $this->assertTrue(Cache::has('member-photo-variant-small:'.$this->hash($path).':card'));
        $this->assertFalse(Cache::has('member-photo-variant-small:'.$this->hash($path).':thumb'));

        // Cached: the file is not inspected again (swapping it for a big one at the same path proves it).
        Storage::disk('local')->put($path, $this->jpeg(1000, 1500));
        $this->assertSame(MemberPhotoVariants::ORIGINAL, MemberPhotoVariants::build($path, 'card'));
        $this->assertSame(MemberPhotoVariants::CREATED, MemberPhotoVariants::build($path, 'thumb'));
    }

    public function test_variants_are_removed_with_their_original_when_a_photo_is_replaced(): void
    {
        StorySetting::current()->forceFill(['media_review_required' => false])->save();
        [$girl, , $path] = $this->girlWithPhoto(1000, 1500);
        $this->makeVariants($path);

        app(ProfileImageSubmissionService::class)->submit($girl, UploadedFile::fake()->image('new.jpg', 600, 600));

        $this->assertNotSame($path, $girl->fresh()->profile_image_path);
        $this->assertVariantsGone($path);
    }

    public function test_variants_are_removed_when_the_old_photo_is_replaced_by_an_approval(): void
    {
        [$girl, , $old] = $this->girlWithPhoto(1000, 1500);
        $pending = 'user-profile-images/'.$girl->id.'/submissions/pending.jpg';
        Storage::disk('local')->put($pending, $this->jpeg(800, 800));
        $girl->forceFill(['pending_profile_image_path' => $pending, 'profile_image_moderation_status' => 'pending'])->save();
        $this->makeVariants($old);

        $this->decide($girl, 'approved');

        $this->assertSame($pending, $girl->fresh()->profile_image_path);
        $this->assertVariantsGone($old);
    }

    public function test_rejecting_a_pending_photo_removes_it_and_any_variants_but_keeps_the_current_photo_variants(): void
    {
        [$girl, , $current] = $this->girlWithPhoto(1000, 1500);
        $pending = 'user-profile-images/'.$girl->id.'/submissions/pending.jpg';
        Storage::disk('local')->put($pending, $this->jpeg(800, 800));
        $girl->forceFill(['pending_profile_image_path' => $pending, 'profile_image_moderation_status' => 'pending'])->save();
        $this->makeVariants($current);
        $this->makeVariants($pending);

        $this->decide($girl, 'rejected');

        Storage::disk('local')->assertMissing($pending);
        $this->assertVariantsGone($pending);
        foreach (array_keys(MemberPhotoVariants::WIDTHS) as $variant) {
            Storage::disk('local')->assertExists(MemberPhotoVariants::pathFor($current, $variant));
        }
    }

    public function test_the_command_generates_variants_and_is_idempotent(): void
    {
        [, , $path] = $this->girlWithPhoto(1000, 1500);
        $noPhoto = $this->boy();
        $noPhoto->forceFill(['profile_image_path' => null])->save();

        $this->artisan('member-photos:variants')->expectsOutputToContain('2 variants created')->assertSuccessful();
        $card = MemberPhotoVariants::pathFor($path, 'card');
        $modified = Storage::disk('local')->lastModified($card);
        $bytes = Storage::disk('local')->get($card);

        $this->artisan('member-photos:variants')->expectsOutputToContain('0 variants created, 2 already existed')->assertSuccessful();
        $this->assertSame($bytes, Storage::disk('local')->get($card));

        Storage::disk('local')->put($card, 'stale');
        $this->artisan('member-photos:variants', ['--force' => true])->expectsOutputToContain('2 variants created')->assertSuccessful();
        $this->assertSame($bytes, Storage::disk('local')->get($card));
        $this->assertSame(480, getimagesizefromstring($bytes)[0]);
        $this->assertGreaterThanOrEqual($modified, Storage::disk('local')->lastModified($card));
    }

    /** @return array{User, User, string} girl with a stored photo, a boy to view it, and the photo's path */
    private function girlWithPhoto(int $width, int $height): array
    {
        $girl = $this->girl();
        $boy = $this->boy(1000);
        $path = 'user-profile-images/'.$girl->id.'/submissions/photo.jpg';
        Storage::disk('local')->put($path, $this->jpeg($width, $height));
        $girl->forceFill(['profile_image_path' => $path])->save();

        return [$girl, $boy, $path];
    }

    private function hash(string $path): string
    {
        return substr(hash('sha256', $path), 0, 24);
    }

    private function jpeg(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, $width, $height, (int) imagecolorallocate($image, 200, 90, 120));
        imagefilledellipse($image, intdiv($width, 2), intdiv($height, 2), intdiv($width, 2), intdiv($height, 3), (int) imagecolorallocate($image, 20, 40, 220));
        ob_start();
        imagejpeg($image, null, 90);
        $bytes = (string) ob_get_clean();

        return $bytes;
    }

    private function makeVariants(string $path): void
    {
        foreach (array_keys(MemberPhotoVariants::WIDTHS) as $variant) {
            $this->assertSame(MemberPhotoVariants::CREATED, MemberPhotoVariants::build($path, $variant));
        }
    }

    private function assertVariantsGone(string $path): void
    {
        foreach (array_keys(MemberPhotoVariants::WIDTHS) as $variant) {
            Storage::disk('local')->assertMissing(MemberPhotoVariants::pathFor($path, $variant));
        }
    }

    private function decide(User $girl, string $decision): void
    {
        $admin = AdminUser::query()->create(['name' => 'Photo Reviewer', 'email' => 'admin'.uniqid().'@example.test', 'password' => Hash::make(self::ADMIN_PASSWORD)]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'super-admin')->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::ADMIN_PASSWORD])->assertRedirect();
        $this->patch('/admin/profile-image-reviews/'.$girl->id, ['decision' => $decision, 'reason' => 'The photo is clear and allowed.'])->assertRedirect();
    }
}
