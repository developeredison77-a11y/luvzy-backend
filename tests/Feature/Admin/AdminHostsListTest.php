<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\AdminPermission;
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

    public function test_admin_users_list_excludes_girls_and_keeps_boys_and_untyped_accounts(): void
    {
        $this->actingAsAdmin($this->createAdminUser('operations-admin'));
        $girl = User::factory()->create(['name' => 'Girl Member', 'email' => 'girl-member@example.test']);
        UserProfile::query()->create(['user_id' => $girl->id, 'account_type' => 'girl']);
        $boy = User::factory()->create(['name' => 'Boy Member', 'email' => 'boy-member@example.test']);
        UserProfile::query()->create(['user_id' => $boy->id, 'account_type' => 'boy']);

        $untyped = User::factory()->create(['name' => 'No Profile']);
        $emptyType = User::factory()->create(['name' => 'Empty Type']);
        UserProfile::query()->create(['user_id' => $emptyType->id, 'account_type' => '']);

        foreach (['/admin/users', '/admin/users?account_type=girl'] as $url) {
            $this->get($url)->assertOk()->assertInertia(fn ($page) => $page
                ->component('Admin/Users/Index')
                ->where('mode', 'users')
                ->where('users.total', 3)
                ->where('analytics.summary.newUsers', 3)
                ->where('can.reorderUsers', true)
                ->where('users.data', fn ($rows) => collect($rows)->pluck('id')->sort()->values()->all() === collect([$boy->id, $untyped->id, $emptyType->id])->sort()->values()->all()));
        }
    }

    /** @return array{0: array<int, User>, 1: array<int, User>} boys (incl. untyped) and girls interleaved in order_number */
    private function interleaved(): array
    {
        $rows = [];
        foreach ([['b1', 'boy'], ['g1', 'girl'], ['b2', null], ['g2', 'girl'], ['b3', 'boy'], ['g3', 'girl']] as $i => [$name, $type]) {
            $user = User::factory()->create(['name' => $name, 'order_number' => $i + 1]);
            if ($type !== null) {
                UserProfile::query()->create(['user_id' => $user->id, 'account_type' => $type]);
            }
            $rows[$name] = $user;
        }

        return $rows;
    }

    public function test_users_reorder_moves_boys_among_boys_and_neighbours_skip_girls(): void
    {
        $this->actingAsAdmin($this->createAdminUser('super-admin'));
        $r = $this->interleaved();

        $this->get('/admin/users')->assertOk()->assertInertia(fn ($page) => $page
            ->where('users.data.0.id', $r['b1']->id)
            ->where('users.total', 3)
            ->where('ordering.previousUserId', null)
            ->where('ordering.nextUserId', null));

        $this->patchJson('/admin/users/order', ['user_id' => $r['b1']->id, 'target_id' => $r['b2']->id, 'placement' => 'after'])->assertSessionHasNoErrors();
        $this->assertLessThan((int) $r['b1']->fresh()->order_number, (int) $r['b2']->fresh()->order_number);
        $this->assertLessThan((int) $r['b3']->fresh()->order_number, (int) $r['b1']->fresh()->order_number);
        $this->assertSame(['b2', 'b1', 'b3'], User::query()->whereIn('id', [$r['b1']->id, $r['b2']->id, $r['b3']->id])->orderBy('order_number')->pluck('name')->all());
        // Girls kept their relative order.
        $this->assertSame(['g1', 'g2', 'g3'], User::query()->whereIn('id', [$r['g1']->id, $r['g2']->id, $r['g3']->id])->orderBy('order_number')->pluck('name')->all());

        // A girl on either side, or a mismatched scope, is refused.
        $this->patchJson('/admin/users/order', ['user_id' => $r['b1']->id, 'target_id' => $r['g1']->id, 'placement' => 'before'])->assertStatus(422);
        $this->patchJson('/admin/users/order', ['user_id' => $r['g1']->id, 'target_id' => $r['b1']->id, 'placement' => 'before'])->assertStatus(422);
        $this->patchJson('/admin/users/order', ['user_id' => $r['g1']->id, 'target_id' => $r['g2']->id, 'placement' => 'before', 'scope' => 'users'])->assertStatus(422);
    }

    public function test_hosts_reorder_moves_girls_among_girls_and_refuses_boy_targets(): void
    {
        $this->actingAsAdmin($this->createAdminUser('super-admin'));
        $r = $this->interleaved();

        $this->get('/admin/hosts?sort=order_number&direction=asc')->assertOk()->assertInertia(fn ($page) => $page
            ->where('can.reorderUsers', true)
            ->where('users.total', 3)
            ->where('users.data.0.id', $r['g1']->id)
            ->where('ordering.previousUserId', null)
            ->where('ordering.nextUserId', null));
        // The default Hosts view stays newest first; the display-order view is the one that moves rows.
        $this->get('/admin/hosts')->assertOk()->assertInertia(fn ($page) => $page->where('can.reorderUsers', true)->where('sorting.sort', 'created_at'));

        $this->patchJson('/admin/users/order', ['user_id' => $r['g3']->id, 'target_id' => $r['g1']->id, 'placement' => 'before', 'scope' => 'hosts'])->assertSessionHasNoErrors();
        $audit = AdminAuditLog::query()->where('action', 'users.reordered')->latest('id')->firstOrFail();
        $this->assertSame('hosts', $audit->after_values['scope']);
        $this->assertSame('Reordered the admin hosts list.', $audit->reason);
        $this->assertSame(['g3', 'g1', 'g2'], User::query()->whereIn('id', [$r['g1']->id, $r['g2']->id, $r['g3']->id])->orderBy('order_number')->pluck('name')->all());
        $this->assertSame(['b1', 'b2', 'b3'], User::query()->whereIn('id', [$r['b1']->id, $r['b2']->id, $r['b3']->id])->orderBy('order_number')->pluck('name')->all());

        $this->patchJson('/admin/users/order', ['user_id' => $r['g1']->id, 'target_id' => $r['b1']->id, 'placement' => 'after', 'scope' => 'hosts'])->assertStatus(422);
        $this->patchJson('/admin/users/order', ['user_id' => $r['b2']->id, 'target_id' => $r['g1']->id, 'placement' => 'after', 'scope' => 'hosts'])->assertStatus(422);
    }

    public function test_neighbour_ids_stay_inside_the_scope_across_pages(): void
    {
        $this->actingAsAdmin($this->createAdminUser('super-admin'));
        $boys = [];
        $girls = [];
        for ($i = 0; $i < 12; $i++) {
            $boy = User::factory()->create(['order_number' => $i * 2 + 1]);
            UserProfile::query()->create(['user_id' => $boy->id, 'account_type' => 'boy']);
            $boys[] = $boy;
            $girl = User::factory()->create(['order_number' => $i * 2 + 2]);
            UserProfile::query()->create(['user_id' => $girl->id, 'account_type' => 'girl']);
            $girls[] = $girl;
        }

        $this->get('/admin/users?per_page=10')->assertOk()->assertInertia(fn ($page) => $page
            ->where('ordering.previousUserId', null)
            ->where('ordering.nextUserId', $boys[10]->id));
        $this->get('/admin/users?per_page=10&page=2')->assertOk()->assertInertia(fn ($page) => $page
            ->where('ordering.previousUserId', $boys[9]->id)
            ->where('ordering.nextUserId', null));
        $this->get('/admin/hosts?sort=order_number&direction=asc&per_page=10')->assertOk()->assertInertia(fn ($page) => $page
            ->where('ordering.nextUserId', $girls[10]->id));
        // The forced girl scope is not leaked as a filter and does not disable neighbours.
        $this->get('/admin/hosts?account_type=girl&sort=order_number&direction=asc&per_page=10')->assertOk()->assertInertia(fn ($page) => $page
            ->missing('filters.account_type')
            ->where('ordering.nextUserId', $girls[10]->id));
        $this->get('/admin/users?account_type=girl&sort=order_number&direction=asc&per_page=10')->assertOk()->assertInertia(fn ($page) => $page
            ->missing('filters.account_type')
            ->where('ordering.nextUserId', $boys[10]->id));
        // A user-applied filter still disables the neighbour lookup.
        $this->get('/admin/hosts?sort=order_number&direction=asc&per_page=10&presence=online')->assertOk()->assertInertia(fn ($page) => $page
            ->where('ordering.nextUserId', null));
    }

    public function test_export_scope_keeps_girls_out_of_users_and_only_girls_in_hosts(): void
    {
        $this->actingAsAdmin($this->createAdminUser('super-admin'));
        $r = $this->interleaved();
        $reason = ['reason' => 'Operations review for the export scope.'];

        $users = $this->post('/admin/users/export', $reason)->assertOk()->streamedContent();
        $this->assertStringContainsString('b1', $users);
        $this->assertStringContainsString('b2', $users);
        $this->assertStringNotContainsString('g1', $users);
        // An explicit users scope wins over a girl filter; a stale Hosts page (girl filter, no scope) still exports girls.
        $withGirlFilter = $this->post('/admin/users/export', $reason + ['account_type' => 'girl', 'scope' => 'users'])->assertOk()->streamedContent();
        $this->assertStringNotContainsString('g1', $withGirlFilter);
        $stale = $this->post('/admin/users/export', $reason + ['account_type' => 'girl'])->assertOk()->streamedContent();
        $this->assertStringContainsString('g1', $stale);
        $this->assertStringNotContainsString('b1', $stale);
        $this->assertSame('hosts', AdminAuditLog::query()->where('action', 'users.export')->latest('id')->firstOrFail()->after_values['scope']);

        $hosts = $this->post('/admin/users/export', $reason + ['scope' => 'hosts'])->assertOk()->streamedContent();
        $this->assertStringContainsString('g1', $hosts);
        $this->assertStringContainsString('g3', $hosts);
        $this->assertStringNotContainsString('b1', $hosts);
        $this->assertStringNotContainsString('b2', $hosts);
    }

    public function test_reorder_needs_users_update_and_changes_nothing_without_it(): void
    {
        $this->actingAsAdmin($this->createAdminUser('customer-support'));
        $r = $this->interleaved();
        $before = User::query()->orderBy('id')->pluck('order_number', 'id')->all();

        $this->get('/admin/hosts')->assertOk()->assertInertia(fn ($page) => $page->where('can.reorderUsers', false));
        $this->patchJson('/admin/users/order', ['user_id' => $r['g3']->id, 'target_id' => $r['g1']->id, 'placement' => 'before', 'scope' => 'hosts'])->assertForbidden();
        $this->patchJson('/admin/users/order', ['user_id' => $r['b3']->id, 'target_id' => $r['b1']->id, 'placement' => 'before'])->assertForbidden();
        $this->assertSame($before, User::query()->orderBy('id')->pluck('order_number', 'id')->all());
    }

    public function test_hosts_list_defaults_to_newest_registration_first(): void
    {
        $this->actingAsAdmin($this->createAdminUser('super-admin'));
        $older = User::factory()->create(['name' => 'Older Host', 'created_at' => now()->subDays(3), 'order_number' => 1]);
        UserProfile::query()->create(['user_id' => $older->id, 'account_type' => 'girl']);
        $newer = User::factory()->create(['name' => 'Newer Host', 'created_at' => now()->subDay(), 'order_number' => 2]);
        UserProfile::query()->create(['user_id' => $newer->id, 'account_type' => 'girl']);

        $this->get('/admin/hosts')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('sorting.sort', 'created_at')
                ->where('sorting.direction', 'desc')
                ->where('users.data.0.id', $newer->id)
                ->where('users.data.1.id', $older->id));

        // The members list keeps its listing-position default.
        $this->get('/admin/users')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('sorting.sort', 'order_number')->where('sorting.direction', 'asc'));
    }

    public function test_navigation_counts_active_hosts_waiting_for_verification(): void
    {
        $make = function (string $type, bool $verified, string $status): void {
            $user = User::factory()->create(['is_verified' => $verified, 'status' => $status]);
            UserProfile::query()->create(['user_id' => $user->id, 'account_type' => $type]);
        };
        $make('girl', false, 'active');
        $make('girl', false, 'active');
        $make('girl', true, 'active');
        $make('girl', false, 'suspended');
        $make('boy', false, 'active');

        $this->actingAsAdmin($this->createAdminUser('super-admin'));
        $this->get('/admin/hosts')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('navigationCounts.pendingHostVerifications', 2));
    }

    public function test_pending_host_verification_count_needs_users_update(): void
    {
        $role = AdminRole::query()->create(['name' => 'Viewer', 'slug' => 'users-viewer']);
        $role->permissions()->attach(AdminPermission::query()->whereIn('slug', ['dashboard.view', 'users.view'])->pluck('id'));
        $admin = AdminUser::query()->create([
            'name' => 'Viewer',
            'email' => 'users-viewer@example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
            'is_active' => true,
        ]);
        $admin->roles()->attach($role->id);
        $this->actingAsAdmin($admin);

        $this->get('/admin/hosts')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('navigationCounts.pendingHostVerifications', null));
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
