<?php

declare(strict_types=1);

namespace Tests\Feature\Safety;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\Story;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;

/** Members, stories and admins used by the report tests. All content is neutral placeholder text. */
trait ReportTestSupport
{
    private function member(string $type): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['status' => 'active', 'is_verified' => true]);
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    private function liveStory(User $owner): Story
    {
        return Story::query()->create([
            'user_id' => $owner->id,
            'media_type' => 'image',
            'media_path' => UploadedFile::fake()->image('story.jpg')->store('website/stories', 'local'),
            'status' => 'approved',
            'approved_at' => now()->subHour(),
            'published_at' => now()->subHour(),
            'expires_at' => now()->addDay(),
        ]);
    }

    private function admin(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Test Administrator',
            'email' => $roleSlug.'-'.uniqid().'@example.test',
            'password' => Hash::make('correct-horse-battery-1'),
            'is_active' => true,
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));

        return $admin;
    }
}
