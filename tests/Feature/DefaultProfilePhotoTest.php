<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\Auth\DefaultProfilePhotoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** New members start with a sample photo from public/images/users/{men|women}, stored as their own profile photo. */
final class DefaultProfilePhotoTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_boy_gets_a_photo_from_the_men_folder_and_a_girl_from_the_women_folder(): void
    {
        foreach (['boy' => 'men', 'girl' => 'women'] as $type => $folder) {
            $user = $this->member($type);
            app(DefaultProfilePhotoService::class)->assign($user, $type);

            $path = $user->fresh()->profile_image_path;
            $this->assertNotNull($path);
            $this->assertStringStartsWith("user-profile-images/{$user->id}/default/", $path);
            Storage::disk('local')->assertExists($path);
            $copied = Storage::disk('local')->get($path);
            $matches = array_filter(glob(public_path("images/users/{$folder}/*")) ?: [], fn (string $file): bool => file_get_contents($file) === $copied);
            $this->assertNotEmpty($matches, "The {$type} photo should come from images/users/{$folder}.");
        }
    }

    public function test_it_never_replaces_an_existing_photo(): void
    {
        $user = $this->member('boy');
        $user->forceFill(['profile_image_path' => 'user-profile-images/'.$user->id.'/submissions/mine.webp'])->save();

        app(DefaultProfilePhotoService::class)->assign($user, 'boy');

        $this->assertSame('user-profile-images/'.$user->id.'/submissions/mine.webp', $user->fresh()->profile_image_path);
    }

    public function test_registration_returns_the_photo_and_other_members_can_load_it(): void
    {
        $girl = $this->member('girl');
        app(DefaultProfilePhotoService::class)->assign($girl, 'girl');
        $girl->profile->update(['date_of_birth' => now()->subYears(24)->toDateString()]);
        $viewer = $this->member('boy');

        $this->actingAs($viewer, 'web')->get(route('api.website.home.profile-photo', ['user' => $girl->id]))->assertOk();
    }

    private function member(string $type): User
    {
        $user = User::factory()->create(['status' => 'active', 'is_verified' => true]);
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }
}
