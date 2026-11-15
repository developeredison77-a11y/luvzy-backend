<?php

namespace Tests\Feature\Admin;

use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\Story;
use App\Models\StoryReport;
use App\Models\User;
use App\Models\UserReport;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminSidebarNavigationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_navigation_counts_include_unresolved_reports_and_pending_withdrawals(): void
    {
        $admin = $this->createAdmin('super-admin');
        $this->signIn($admin);

        UserReport::query()->create(['category' => 'safety', 'status' => 'open']);
        UserReport::query()->create(['category' => 'safety', 'status' => 'under_review']);
        UserReport::query()->create(['category' => 'safety', 'status' => 'resolved']);
        UserReport::query()->create(['category' => 'safety', 'status' => 'dismissed']);
        UserReport::query()->create(['category' => 'safety', 'status' => 'archived']);

        $story = Story::query()->create(['user_id' => User::factory()->create()->id, 'media_type' => 'image']);
        StoryReport::query()->create(['story_id' => $story->id, 'category' => 'safety_concern', 'status' => 'open']);
        StoryReport::query()->create(['story_id' => $story->id, 'category' => 'safety_concern', 'status' => 'under_review']);
        StoryReport::query()->create(['story_id' => $story->id, 'category' => 'safety_concern', 'status' => 'dismissed']);
        StoryReport::query()->create(['story_id' => $story->id, 'category' => 'safety_concern', 'status' => 'archived']);

        $this->makeWithdrawal('pending');
        $this->makeWithdrawal('pending');
        $this->makeWithdrawal('approved');

        $this->get('/admin/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('navigationCounts.userReports', 2)
                ->where('navigationCounts.storyReports', 2)
                ->where('navigationCounts.withdrawals', 2));

        UserReport::query()->create(['category' => 'safety', 'status' => 'open']);
        StoryReport::query()->create(['story_id' => $story->id, 'category' => 'safety_concern', 'status' => 'open']);
        $this->makeWithdrawal('pending');

        $this->get('/admin/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('navigationCounts.userReports', 3)
                ->where('navigationCounts.storyReports', 3)
                ->where('navigationCounts.withdrawals', 3));
    }

    public function test_navigation_counts_are_not_shared_without_related_permissions(): void
    {
        UserReport::query()->create(['category' => 'safety', 'status' => 'open']);
        $story = Story::query()->create(['user_id' => User::factory()->create()->id, 'media_type' => 'image']);
        StoryReport::query()->create(['story_id' => $story->id, 'category' => 'safety_concern', 'status' => 'open']);
        $this->makeWithdrawal('pending');

        $role = AdminRole::query()->create(['name' => 'Dashboard only', 'slug' => 'dashboard-only']);
        $role->permissions()->attach(AdminPermission::query()->where('slug', 'dashboard.view')->value('id'));
        $admin = AdminUser::query()->create([
            'name' => 'Dashboard Viewer',
            'email' => 'dashboard-only@example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach($role->id);
        $this->signIn($admin);

        $this->get('/admin/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('navigationCounts.userReports', null)
                ->where('navigationCounts.storyReports', null)
                ->where('navigationCounts.withdrawals', null));
    }

    private function createAdmin(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Sidebar Reviewer',
            'email' => $roleSlug.'@sidebar.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));

        return $admin;
    }

    private function signIn(AdminUser $admin): void
    {
        $this->post('/admin/login', [
            'email' => $admin->email,
            'password' => 'correct-horse-battery-staple',
        ])->assertRedirect('/admin/dashboard');
    }

    private function makeWithdrawal(string $status): void
    {
        DB::table('withdrawal_requests')->insert([
            'request_reference' => (string) Str::uuid(),
            'user_id' => User::factory()->create()->id,
            'amount_minor' => 50000,
            'currency' => 'INR',
            'status' => $status,
            'requested_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
