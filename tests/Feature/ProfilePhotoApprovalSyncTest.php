<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\User;
use App\Support\MemberPhoto;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** An approved profile picture shows up everywhere at once: versioned URLs, revalidating photo routes and realtime hints. */
final class ProfilePhotoApprovalSyncTest extends TestCase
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

    public function test_the_version_follows_the_approved_image_only(): void
    {
        $this->assertNull(MemberPhoto::version(null));
        $this->assertNull(MemberPhoto::version(''));
        $a = MemberPhoto::version('user-profile-images/1/submissions/a.jpg');
        $this->assertSame($a, MemberPhoto::version('user-profile-images/1/submissions/a.jpg'));
        $this->assertNotSame($a, MemberPhoto::version('user-profile-images/1/submissions/b.jpg'));
        $this->assertNull(MemberPhoto::url((new User)->forceFill(['id' => 5, 'profile_image_path' => null])));
    }

    public function test_approval_changes_the_photo_url_in_every_payload(): void
    {
        [$girl, $boy] = $this->girlWithApprovedAndPendingPhoto();
        $oldVersion = MemberPhoto::version($girl->profile_image_path);

        $this->actingAs($boy);
        $before = $this->photoUrlsFor($girl);
        $this->assertNotEmpty($before);
        foreach ($before as $where => $url) {
            $this->assertStringContainsString('v='.$oldVersion, $url, $where);
        }

        $this->approve($girl);
        $girl->refresh();
        $newVersion = MemberPhoto::version($girl->profile_image_path);
        $this->assertNotSame($oldVersion, $newVersion);

        $this->actingAs($boy, 'web');
        $after = $this->photoUrlsFor($girl);
        $this->assertSame(array_keys($before), array_keys($after));
        foreach ($after as $where => $url) {
            $this->assertStringContainsString('v='.$newVersion, $url, $where);
            $this->assertStringNotContainsString('v='.$oldVersion, $url, $where);
        }
    }

    public function test_the_photo_route_caches_only_a_matching_version_and_revalidates_otherwise(): void
    {
        [$girl, $boy] = $this->girlWithApprovedAndPendingPhoto();
        $version = MemberPhoto::version($girl->profile_image_path);
        $this->actingAs($boy);

        $versioned = $this->get('/api/v1/home/profiles/'.$girl->id.'/photo?v='.$version)->assertOk();
        $this->assertSame('immutable, max-age=31536000, private', $versioned->headers->get('Cache-Control'));
        $this->assertNotNull($versioned->headers->get('ETag'));

        foreach (['', '?v=stale0000000'] as $query) {
            $plain = $this->get('/api/v1/home/profiles/'.$girl->id.'/photo'.$query)->assertOk();
            $this->assertSame('no-cache, private', $plain->headers->get('Cache-Control'), $query);
            $this->assertSame($versioned->headers->get('ETag'), $plain->headers->get('ETag'));
            $this->assertNotNull($plain->headers->get('Last-Modified'));
        }

        // Revalidation: the validator answers 304, and a changed photo has a different validator.
        $etag = (string) $versioned->headers->get('ETag');
        $this->get('/api/v1/home/profiles/'.$girl->id.'/photo', ['If-None-Match' => $etag])->assertStatus(304);

        $this->approve($girl);
        $this->actingAs($boy, 'web');
        $fresh = $this->get('/api/v1/home/profiles/'.$girl->id.'/photo', ['If-None-Match' => $etag])->assertOk();
        $this->assertNotSame($etag, $fresh->headers->get('ETag'));
        $this->assertSame('new-image', $fresh->streamedContent());
    }

    public function test_a_pending_photo_is_never_served_to_anyone_else(): void
    {
        [$girl, $boy] = $this->girlWithApprovedAndPendingPhoto();

        $this->actingAs($boy);
        $this->assertSame('old-image', $this->get('/api/v1/home/profiles/'.$girl->id.'/photo')->assertOk()->streamedContent());

        $this->actingAs($girl);
        $this->assertSame('old-image', $this->get('/api/v1/home/profiles/'.$girl->id.'/photo')->assertOk()->streamedContent());
    }

    public function test_approval_tells_the_member_and_the_opposite_role_to_refetch_photo_payloads(): void
    {
        [$girl] = $this->girlWithApprovedAndPendingPhoto();
        Event::fake([MemberPageUpdated::class]);

        $this->approve($girl);

        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->userId === $girl->id && $e->resources === ['profile', 'account']);
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->userId === 0 && $e->audienceRole === 'boy'
            && array_diff(['home', 'profile', 'profiles', 'explore', 'favorites', 'likes', 'chat', 'calls', 'stories', 'spotlight'], $e->resources) === []);
    }

    /** @return array{User, User} */
    private function girlWithApprovedAndPendingPhoto(): array
    {
        $girl = $this->girl();
        $boy = $this->boy(1000);
        $old = 'user-profile-images/'.$girl->id.'/submissions/old.jpg';
        $new = 'user-profile-images/'.$girl->id.'/submissions/new.jpg';
        Storage::disk('local')->put($old, 'old-image');
        Storage::disk('local')->put($new, 'new-image');
        $girl->forceFill(['profile_image_path' => $old, 'pending_profile_image_path' => $new, 'profile_image_moderation_status' => 'pending'])->save();
        DB::table('user_interactions')->insert(['user_id' => $boy->id, 'target_user_id' => $girl->id, 'type' => 'like', 'created_at' => now(), 'updated_at' => now()]);

        return [$girl, $boy];
    }

    /** @return array<string,string> where => photo URL, for the payloads that carry the girl's picture to a boy */
    private function photoUrlsFor(User $girl): array
    {
        $urls = ['profile' => (string) $this->getJson('/api/v1/home/profiles/'.$girl->id)->assertOk()->json('data.photo')];
        foreach (['explore' => '/api/v1/home/explore?per_page=50', 'active-profiles' => '/api/v1/home/active-profiles', 'favorites' => '/api/v1/home/favorites'] as $name => $uri) {
            $row = collect($this->getJson($uri)->assertOk()->json('data'))->first(fn (array $item): bool => ($item['id'] ?? null) === $girl->id);
            if ($row !== null) {
                $urls[$name] = (string) $row['photo'];
            }
        }

        return $urls;
    }

    private function approve(User $girl): void
    {
        $admin = AdminUser::query()->create(['name' => 'Photo Reviewer', 'email' => 'admin'.uniqid().'@example.test', 'password' => Hash::make(self::ADMIN_PASSWORD)]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'super-admin')->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::ADMIN_PASSWORD])->assertRedirect();
        $this->patch('/admin/profile-image-reviews/'.$girl->id, ['decision' => 'approved', 'reason' => 'The photo is clear and allowed.'])->assertRedirect();
    }
}
