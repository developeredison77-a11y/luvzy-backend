<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\UserProfile;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class AdminHostsListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_hosts_list_shows_only_girl_accounts_with_mode_hosts(): void
    {
        $this->actingAsAdmin($this->createAdminUser('operations-admin'));
        $girl = User::factory()->create(['name' => 'Mira Host', 'email' => 'mira-host@example.test']);
        UserProfile::query()->create(['user_id' => $girl->id, 'account_type' => 'girl', 'city' => 'Pune']);
        $boy = User::factory()->create(['name' => 'Boy Host', 'email' => 'boy-host@example.test']);
        UserProfile::query()->create(['user_id' => $boy->id, 'account_type' => 'boy']);

        $this->get('/admin/hosts')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Users/Index')
                ->where('mode', 'hosts')
                ->where('users.total', 1)
                ->where('users.data.0.id', $girl->id)
                ->where('users.data.0.accountType', 'girl')
                ->where('users.data.0.presenceStatus', 'unknown')
                ->missing('users.data.0.email'));
    }

    public function test_hosts_list_applies_online_and_offline_presence_filters(): void
    {
        $this->actingAsAdmin($this->createAdminUser('operations-admin'));
        $onlineGirl = User::factory()->create(['name' => 'Online Host', 'email' => 'online-host@example.test']);
        UserProfile::query()->create(['user_id' => $onlineGirl->id, 'account_type' => 'girl']);
        DB::table('users')->where('id', $onlineGirl->id)->update(['presence_status' => 'online']);
        $offlineGirl = User::factory()->create(['name' => 'Offline Host', 'email' => 'offline-host@example.test']);
        UserProfile::query()->create(['user_id' => $offlineGirl->id, 'account_type' => 'girl']);
        DB::table('users')->where('id', $offlineGirl->id)->update(['presence_status' => 'offline']);

        $this->get('/admin/hosts?presence=online')->assertOk()->assertInertia(fn ($page) => $page
            ->where('users.total', 1)
            ->where('users.data.0.id', $onlineGirl->id));

        $this->get('/admin/hosts?presence=offline')->assertOk()->assertInertia(fn ($page) => $page
            ->where('users.total', 1)
            ->where('users.data.0.id', $offlineGirl->id));
    }

    public function test_hosts_list_search_filters_within_girl_accounts(): void
    {
        $this->actingAsAdmin($this->createAdminUser('operations-admin'));
        $girl = User::factory()->create(['name' => 'Mira Host', 'email' => 'mira-host@example.test']);
        UserProfile::query()->create(['user_id' => $girl->id, 'account_type' => 'girl']);
        $otherGirl = User::factory()->create(['name' => 'Sara Host', 'email' => 'sara-host@example.test']);
        UserProfile::query()->create(['user_id' => $otherGirl->id, 'account_type' => 'girl']);
        $boy = User::factory()->create(['name' => 'Mira Boy', 'email' => 'mira-boy@example.test']);
        UserProfile::query()->create(['user_id' => $boy->id, 'account_type' => 'boy']);

        $this->get('/admin/hosts?search=Mira')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/Users/Index')
            ->where('mode', 'hosts')
            ->where('users.total', 1)
            ->where('users.data.0.id', $girl->id)
            ->where('users.data.0.accountType', 'girl'));
    }

    public function test_admin_without_users_view_permission_cannot_open_the_hosts_list(): void
    {
        $this->actingAsAdmin($this->createAdminUser('analytics-viewer'));

        $this->get('/admin/hosts')->assertForbidden();
    }

    public function test_admin_users_list_still_lists_both_account_types_with_mode_users(): void
    {
        $this->actingAsAdmin($this->createAdminUser('operations-admin'));
        $girl = User::factory()->create(['name' => 'Girl Member', 'email' => 'girl-member@example.test']);
        UserProfile::query()->create(['user_id' => $girl->id, 'account_type' => 'girl']);
        $boy = User::factory()->create(['name' => 'Boy Member', 'email' => 'boy-member@example.test']);
        UserProfile::query()->create(['user_id' => $boy->id, 'account_type' => 'boy']);

        $this->get('/admin/users')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/Users/Index')
            ->where('mode', 'users')
            ->where('users.total', 2));
    }

    private function createAdminUser(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Admin Test',
            'email' => $roleSlug.'@example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
            'is_active' => true,
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));

        return $admin;
    }
}
