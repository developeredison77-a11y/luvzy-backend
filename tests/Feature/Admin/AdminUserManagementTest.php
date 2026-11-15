<?php

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\UserProfile;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminUserManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_user_list_search_and_filters_are_server_side_and_profile_data_is_minimized(): void
    {
        $admin = $this->loginAs('operations-admin');
        $target = User::factory()->create(['name' => 'Mira Test', 'email' => 'mira@example.test']);
        UserProfile::query()->create(['user_id' => $target->id, 'account_type' => 'girl', 'city' => 'Pune']);
        User::factory()->create(['name' => 'Other Person', 'email' => 'other@example.test']);

        $this->get('/admin/users?search=Mira&account_type=girl&sort=name&direction=asc&per_page=10')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Users/Index')
                ->where('users.total', 1)
                ->where('users.data.0.id', $target->id)
                ->where('users.data.0.accountType', 'girl')
                ->where('users.data.0.profileImageUrl', null)
                ->where('users.data.0.presenceStatus', 'unknown')
                ->where('can.managePresence', true)
                ->where('analytics.summary.matchingUsers', 1)
                ->where('analytics.profileCoverage.population', 1)
                ->where('analytics.profileCoverage.profile_record', 1)
                ->where('analytics.profileCoverage.account_type', 1)
                ->where('analytics.profileCoverage.city', 1)
                ->where('analytics.profileCoverage.date_of_birth', 0)
                ->where('analytics.accountTypes.0.segment', 'girl')
                ->where('analytics.accountTypes.0.count', 1)
                ->missing('users.data.0.email'));

        $this->get('/admin/users/'.$target->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Users/Show')
                ->where('user.profile.city', 'Pune')
                ->where('user.contact', null));
    }

    public function test_support_role_cannot_view_restricted_profile_fields(): void
    {
        $this->loginAs('customer-support');
        $user = User::factory()->create();
        UserProfile::query()->create(['user_id' => $user->id, 'account_type' => 'boy', 'city' => 'Kochi']);

        $this->get('/admin/users/'.$user->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('user.profile', null));
    }

    public function test_admin_can_upload_replace_and_view_a_user_profile_image_with_audited_field_names_only(): void
    {
        $admin = $this->loginAs('operations-admin');
        Storage::fake('local');
        $user = User::factory()->create(['name' => 'Profile Image Test']);
        UserProfile::query()->create(['user_id' => $user->id, 'account_type' => 'girl', 'city' => 'Pune']);

        $this->post('/admin/users/'.$user->id, [
            '_method' => 'PATCH',
            'name' => $user->name,
            'reason' => 'Support approved a profile image update.',
            'profile_image' => UploadedFile::fake()->image('first.png', 100, 100),
        ])->assertRedirect(route('admin.users.show', $user));

        $firstPath = $user->fresh()->profile_image_path;
        $this->assertIsString($firstPath);
        $this->assertSame('Pune', $user->profile()->firstOrFail()->city);
        Storage::disk('local')->assertExists($firstPath);
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_user_id' => $admin->id,
            'action' => 'users.updated',
            'subject_id' => (string) $user->id,
            'reason' => 'Support approved a profile image update.',
        ]);
        $audit = AdminAuditLog::query()->where('action', 'users.updated')->latest('id')->firstOrFail();
        $this->assertSame(['changed_fields' => ['profile_image']], $audit->after_values);
        $this->assertStringNotContainsString($firstPath, json_encode($audit->toArray(), JSON_THROW_ON_ERROR));

        $this->get(route('admin.users.profile-image', $user))
            ->assertOk()
            ->assertHeader('content-type', 'image/png')
            ->assertHeader('cache-control', 'no-store, private')
            ->assertHeader('x-content-type-options', 'nosniff');
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_user_id' => $admin->id,
            'action' => 'users.profile_image_viewed',
            'subject_id' => (string) $user->id,
        ]);

        $this->get('/admin/users')->assertInertia(fn ($page) => $page
            ->where('can.viewProfileImages', true)
            ->where('users.data.0.profileImageUrl', route('admin.users.profile-image', $user))
            ->missing('users.data.0.profile_image_path'));

        $this->post('/admin/users/'.$user->id, [
            '_method' => 'PATCH',
            'name' => $user->name,
            'reason' => 'Support rejected an invalid profile image replacement.',
            'profile_image' => UploadedFile::fake()->create('not-image.txt', 2, 'text/plain'),
        ])->assertSessionHasErrors('profile_image');
        $this->assertSame($firstPath, $user->fresh()->profile_image_path);
        Storage::disk('local')->assertExists($firstPath);

        $this->post('/admin/users/'.$user->id, [
            '_method' => 'PATCH',
            'name' => $user->name,
            'reason' => 'Support approved a replacement profile image.',
            'profile_image' => UploadedFile::fake()->image('replacement.jpg', 128, 128),
        ])->assertRedirect(route('admin.users.show', $user));

        $replacementPath = $user->fresh()->profile_image_path;
        $this->assertNotSame($firstPath, $replacementPath);
        Storage::disk('local')->assertMissing($firstPath);
        Storage::disk('local')->assertExists($replacementPath);
    }

    public function test_profile_image_upload_validation_and_view_permissions_are_enforced(): void
    {
        $this->loginAs('operations-admin');
        Storage::fake('local');
        $user = User::factory()->create();

        $this->post('/admin/users/'.$user->id, [
            '_method' => 'PATCH',
            'name' => $user->name,
            'reason' => 'Support approved a profile image update.',
            'profile_image' => UploadedFile::fake()->create('not-image.txt', 2, 'text/plain'),
        ])->assertSessionHasErrors('profile_image');
        $this->assertNull($user->fresh()->profile_image_path);
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->post('/admin/users/'.$user->id, [
            '_method' => 'PATCH',
            'name' => $user->name,
            'reason' => 'Support approved a profile image update.',
            'profile_image' => UploadedFile::fake()->image('too-large.png', 32, 32)->size(5121),
        ])->assertSessionHasErrors('profile_image');

        $this->post('/admin/users/'.$user->id, [
            '_method' => 'PATCH',
            'name' => $user->name,
            'reason' => 'Support approved a profile image update.',
            'profile_image' => UploadedFile::fake()->image('too-wide.png', 4097, 1),
        ])->assertSessionHasErrors('profile_image');

        $this->assertNull($user->fresh()->profile_image_path);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertFileExists(public_path('images/defaults/default-image.png'));

        $this->post('/admin/logout');
        $this->loginAs('customer-support');
        $this->get(route('admin.users.profile-image', $user))->assertForbidden();
        $this->get('/admin/users/'.$user->id.'/edit')->assertForbidden();
        $this->get('/admin/users')->assertInertia(fn ($page) => $page
            ->where('can.viewProfileImages', false)
            ->where('users.data.0.profileImageUrl', null)
            ->missing('users.data.0.profile_image_path'));
    }

    public function test_user_status_change_requires_reason_permission_and_writes_history_and_audit(): void
    {
        $admin = $this->loginAs('operations-admin');
        $user = User::factory()->create(['status' => 'active']);

        $this->patch('/admin/users/'.$user->id.'/status', ['status' => 'suspended', 'reason' => ''])
            ->assertSessionHasErrors('reason');
        $this->assertSame('active', $user->fresh()->status);

        $this->patch('/admin/users/'.$user->id.'/status', [
            'status' => 'suspended',
            'reason' => 'Repeated abusive behavior reported by several members.',
        ])->assertRedirect();

        $this->assertSame('suspended', $user->fresh()->status);
        $this->assertDatabaseHas('user_status_histories', [
            'user_id' => $user->id,
            'admin_user_id' => $admin->id,
            'from_status' => 'active',
            'to_status' => 'suspended',
        ]);
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_user_id' => $admin->id,
            'action' => 'users.status_changed',
            'subject_id' => (string) $user->id,
            'reason' => 'Repeated abusive behavior reported by several members.',
        ]);

        $this->patch('/admin/users/'.$user->id.'/status', [
            'status' => 'active',
            'reason' => 'Access restored after the support review was completed.',
        ])->assertRedirect();

        $this->assertSame('active', $user->fresh()->status);
        $this->assertDatabaseHas('user_status_histories', [
            'user_id' => $user->id,
            'admin_user_id' => $admin->id,
            'from_status' => 'suspended',
            'to_status' => 'active',
        ]);
    }

    public function test_status_change_rejects_noop_and_requires_suspend_permission(): void
    {
        $this->loginAs('operations-admin');
        $user = User::factory()->create(['status' => 'active']);

        $this->patch('/admin/users/'.$user->id.'/status', [
            'status' => 'active',
            'reason' => 'Support requested an account status review.',
        ])->assertSessionHasErrors('status');

        $this->assertSame(0, $user->statusHistories()->count());
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'users.status_changed')->count());

        $this->post('/admin/logout');
        $this->loginAs('customer-support');
        $this->patch('/admin/users/'.$user->id.'/status', [
            'status' => 'suspended',
            'reason' => 'Support requested an account status review.',
        ])->assertForbidden();

        $this->assertSame('active', $user->fresh()->status);
        $this->assertSame(0, $user->statusHistories()->count());
    }

    public function test_admin_can_set_manual_presence_with_reason_and_audit(): void
    {
        $admin = $this->loginAs('operations-admin');
        $user = User::factory()->create();

        $this->patch('/admin/users/'.$user->id.'/presence', [
            'presence' => 'offline',
            'reason' => 'Support requested a manual availability update.',
        ])->assertRedirect();

        $this->assertSame('offline', $user->fresh()->presence_status);
        $this->patch('/admin/users/'.$user->id.'/presence', [
            'presence' => 'online',
            'reason' => 'Support requested a manual availability update.',
        ])->assertRedirect();

        $this->assertSame('online', $user->fresh()->presence_status);
        $audit = AdminAuditLog::query()->where('action', 'users.presence_changed')->latest('id')->firstOrFail();
        $this->assertSame($admin->id, $audit->admin_user_id);
        $this->assertSame((string) $user->id, $audit->subject_id);
        $this->assertSame('Support requested a manual availability update.', $audit->reason);
        $this->assertSame(['presence_status' => 'online'], $audit->after_values);

        $this->patch('/admin/users/'.$user->id.'/presence', [
            'presence' => 'offline',
            'reason' => 'Support requested a manual availability update.',
        ])->assertRedirect();
        $this->assertSame('offline', $user->fresh()->presence_status);
    }

    public function test_manual_presence_requires_a_reason_and_update_permission(): void
    {
        $this->loginAs('operations-admin');
        $user = User::factory()->create();

        $this->patch('/admin/users/'.$user->id.'/presence', [
            'presence' => 'available',
            'reason' => 'Support requested a manual availability update.',
        ])->assertSessionHasErrors('presence');

        $this->patch('/admin/users/'.$user->id.'/presence', [
            'presence' => 'online',
            'reason' => '',
        ])->assertSessionHasErrors('reason');
        $this->assertSame('unknown', $user->fresh()->presence_status);

        $this->post('/admin/logout');
        $this->loginAs('customer-support');
        $this->patch('/admin/users/'.$user->id.'/presence', [
            'presence' => 'online',
            'reason' => 'Support requested a manual availability update.',
        ])->assertForbidden();
        $this->assertSame('unknown', $user->fresh()->presence_status);
    }

    public function test_user_filter_sort_values_are_allowlisted_and_unauthorized_list_access_is_denied(): void
    {
        $this->loginAs('analytics-viewer');
        $this->get('/admin/users')->assertForbidden();

        $this->loginAs('operations-admin');
        $this->get('/admin/users?sort=password&direction=desc')->assertSessionHasErrors('sort');
    }

    public function test_user_analytics_date_window_is_bounded(): void
    {
        $this->loginAs('operations-admin');

        $this->get('/admin/users?from='.now()->subDays(400)->toDateString().'&to='.now()->toDateString())
            ->assertSessionHasErrors('to');
    }

    public function test_super_admin_can_export_filtered_minimized_csv_with_reason_audited(): void
    {
        $admin = $this->loginAs('super-admin');
        User::factory()->create(['name' => '=SUM(1,1)', 'email' => 'private@example.test']);
        User::factory()->create(['name' => 'Excluded member', 'email' => 'excluded@example.test']);

        $response = $this->post('/admin/users/export', [
            'search' => 'SUM',
            'reason' => 'Monthly operations review approved by team lead.',
        ]);

        $response->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $csv = $response->streamedContent();
        $this->assertStringContainsString("'=SUM", $csv);
        $this->assertStringNotContainsString('private@example.test', $csv);
        $this->assertStringNotContainsString('excluded@example.test', $csv);
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_user_id' => $admin->id,
            'action' => 'users.export',
            'reason' => 'Monthly operations review approved by team lead.',
        ]);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'users.export')->firstOrFail()->after_values['row_count']);
    }

    public function test_user_export_requires_permission_and_reason(): void
    {
        $this->loginAs('super-admin');
        $this->from('/admin/users')->post('/admin/users/export', [])->assertSessionHasErrors('reason');

        $this->post('/admin/logout');
        $this->loginAs('operations-admin');
        $this->post('/admin/users/export', ['reason' => 'Authorized operations data review.'])->assertForbidden();
    }

    private function loginAs(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Admin Test',
            'email' => $roleSlug.'@example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', [
            'email' => $admin->email,
            'password' => 'correct-horse-battery-staple',
        ]);

        return $admin;
    }
}
