<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Admin\AdminMfaService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

final class AdminSecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct-horse-battery-staple';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    // ---- M-05

    public function test_an_admin_with_admins_manage_cannot_demote_a_super_admin(): void
    {
        $actor = $this->adminWithPermissions('delegator@example.test', ['admins.manage', 'dashboard.view']);
        $targetSuper = $this->adminWithRole('super-admin', 'root@example.test');
        $this->adminWithRole('super-admin', 'root2@example.test');
        $this->login($actor);

        $this->patch('/admin/administrators/'.$targetSuper->id.'/role', [
            'role_id' => $this->lowRoleId(['dashboard.view']),
            'reason' => 'Trying to demote a super administrator.',
        ])->assertForbidden();

        $this->assertSame(['super-admin'], $targetSuper->fresh()->roles()->pluck('slug')->all());
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_user_id' => $actor->id,
            'action' => 'admins.role_assigned',
            'result' => 'denied',
            'subject_id' => (string) $targetSuper->id,
        ]);
    }

    public function test_an_admin_cannot_change_the_role_of_an_admin_holding_more_access_than_their_own(): void
    {
        $actor = $this->adminWithPermissions('delegator@example.test', ['admins.manage', 'dashboard.view']);
        $target = $this->adminWithRole('finance-manager', 'finance@example.test');
        $this->login($actor);

        $this->patch('/admin/administrators/'.$target->id.'/role', [
            'role_id' => $this->lowRoleId(['dashboard.view']),
            'reason' => 'Trying to strip a more privileged administrator.',
        ])->assertForbidden();

        $this->assertSame(['finance-manager'], $target->fresh()->roles()->pluck('slug')->all());
    }

    public function test_an_admin_with_admins_manage_can_still_change_a_peer_within_their_own_access(): void
    {
        $actor = $this->adminWithPermissions('delegator@example.test', ['admins.manage', 'dashboard.view']);
        $target = $this->adminWithPermissions('peer@example.test', ['dashboard.view']);
        $newRole = AdminRole::query()->create(['name' => 'Other low', 'slug' => 'other-low']);
        $newRole->permissions()->sync(AdminPermission::query()->where('slug', 'dashboard.view')->pluck('id'));
        $this->login($actor);

        $this->patch('/admin/administrators/'.$target->id.'/role', [
            'role_id' => $newRole->id,
            'reason' => 'Moving a low-access peer to another low role.',
        ])->assertRedirect();

        $this->assertSame(['other-low'], $target->fresh()->roles()->pluck('slug')->all());
    }

    // ---- M-06 / L-08

    public function test_campaign_recipient_search_hides_and_ignores_email_without_contact_permission(): void
    {
        $member = User::factory()->create(['name' => 'Asha Member', 'email' => 'secret.address@example.test', 'status' => 'active']);
        $member->profile()->create(['account_type' => 'boy', 'notifications_enabled' => true]);
        $this->login($this->adminWithPermissions('campaigns@example.test', ['notifications.templates.manage', 'dashboard.view']));

        $this->getJson('/admin/notification-campaigns/recipients?search=secret.addr')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/admin/notification-campaigns/recipients?search=Asha')->assertOk()
            ->assertJsonPath('data.0.id', $member->id)
            ->assertJsonPath('data.0.email', null);
    }

    public function test_campaign_recipient_search_returns_email_with_contact_permission_and_escapes_wildcards(): void
    {
        $member = User::factory()->create(['name' => 'Asha Member', 'email' => 'visible@example.test', 'status' => 'active']);
        $member->profile()->create(['account_type' => 'boy', 'notifications_enabled' => true]);
        $this->login($this->adminWithPermissions('campaigns@example.test', ['notifications.templates.manage', 'dashboard.view', 'users.contact.view']));

        $this->getJson('/admin/notification-campaigns/recipients?search=visible@')->assertOk()
            ->assertJsonPath('data.0.email', 'visible@example.test');
        $this->getJson('/admin/notification-campaigns/recipients?search=%25%25')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/admin/notification-campaigns/recipients?search=__')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_campaign_recipient_search_is_throttled(): void
    {
        $this->login($this->adminWithPermissions('campaigns@example.test', ['notifications.templates.manage', 'dashboard.view']));

        for ($i = 0; $i < 30; $i++) {
            $this->getJson('/admin/notification-campaigns/recipients?search=ab')->assertOk();
        }
        $this->getJson('/admin/notification-campaigns/recipients?search=ab')->assertStatus(429);
    }

    public function test_user_list_search_does_not_match_email_without_contact_permission(): void
    {
        User::factory()->create(['name' => 'Plain Name', 'email' => 'oracle.target@example.test']);
        $this->login($this->adminWithPermissions('viewer@example.test', ['users.view', 'dashboard.view']));

        $this->get('/admin/users?search=oracle.target')->assertOk()
            ->assertInertia(fn ($page) => $page->has('users.data', 0));
    }

    // ---- M-07

    public function test_changing_a_members_phone_requires_a_recent_mfa_check_and_ends_their_sessions(): void
    {
        config(['admin.mfa.enforced' => true]);
        $admin = $this->enrolled('editor@example.test', ['users.view', 'users.update', 'users.profile.view', 'users.contact.view', 'dashboard.view']);
        $member = $this->memberWithPhone('+919876543210');
        $member->createToken('app');
        $payload = [
            'name' => 'Phone Member',
            'phone_number' => '+919876543299',
            'reason' => 'Member proved ownership of the new number.',
        ];

        $this->verified($admin, 3600);
        $this->patch('/admin/users/'.$member->id, $payload)->assertRedirect()->assertSessionHas('error');
        $this->assertSame('+919876543210', $member->fresh()->phone_number);
        $this->assertSame(1, $member->tokens()->count());

        $this->verified($admin, 30);
        $this->patch('/admin/users/'.$member->id, $payload)->assertRedirect();
        $this->assertSame('+919876543299', $member->fresh()->phone_number);
        $this->assertSame(0, $member->tokens()->count());
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'users.updated', 'subject_id' => (string) $member->id]);
    }

    public function test_a_profile_edit_without_a_phone_change_needs_no_fresh_mfa_and_keeps_sessions(): void
    {
        config(['admin.mfa.enforced' => true]);
        $admin = $this->enrolled('editor@example.test', ['users.view', 'users.update', 'users.profile.view', 'users.contact.view', 'dashboard.view']);
        $member = $this->memberWithPhone('+919876543210');
        $member->createToken('app');

        $this->verified($admin, 3600);
        $this->patch('/admin/users/'.$member->id, [
            'name' => 'Renamed Member',
            'phone_number' => '+919876543210',
            'expected' => ['phone_number' => '+919876543210'],
            'reason' => 'Corrected the display name per support ticket.',
        ])->assertRedirect();

        $this->assertSame('Renamed Member', $member->fresh()->name);
        $this->assertSame(1, $member->tokens()->count());
    }

    public function test_a_phone_sent_without_a_matching_expected_value_needs_fresh_mfa(): void
    {
        config(['admin.mfa.enforced' => true]);
        $admin = $this->enrolled('editor@example.test', ['users.view', 'users.update', 'users.profile.view', 'users.contact.view', 'dashboard.view']);
        $member = $this->memberWithPhone('+919876543210');
        $this->verified($admin, 3600);

        // Same number as the route-bound row, but no expected value proving the admin did not change it.
        $this->patch('/admin/users/'.$member->id, ['name' => 'Renamed Member', 'phone_number' => '+919876543210', 'reason' => 'Corrected the display name per support ticket.'])
            ->assertRedirect()->assertSessionHas('error');
        $this->assertSame('Phone Member', $member->fresh()->name);

        // Expected differs from the submitted number: it is a change, so it needs the step-up too.
        $this->patch('/admin/users/'.$member->id, ['phone_number' => '+919876543299', 'expected' => ['phone_number' => '+919876543210'], 'reason' => 'Member proved ownership of the new number.'])
            ->assertRedirect()->assertSessionHas('error');
        $this->assertSame('+919876543210', $member->fresh()->phone_number);
    }

    public function test_an_unchanged_phone_that_changed_underneath_is_rejected_as_stale_without_a_step_up(): void
    {
        config(['admin.mfa.enforced' => true]);
        $admin = $this->enrolled('editor@example.test', ['users.view', 'users.update', 'users.profile.view', 'users.contact.view', 'dashboard.view']);
        $member = $this->memberWithPhone('+919876543210');
        $this->verified($admin, 3600);
        $member->forceFill(['phone_number' => '+919876543277'])->save();

        $this->patch('/admin/users/'.$member->id, ['name' => 'Renamed Member', 'phone_number' => '+919876543210', 'expected' => ['phone_number' => '+919876543210'], 'reason' => 'Corrected the display name per support ticket.'])
            ->assertRedirect(route('admin.users.edit', $member));
        $this->assertSame('+919876543277', $member->fresh()->phone_number);
        $this->assertSame('Phone Member', $member->fresh()->name);
    }

    // ---- L-04 / L-06 / L-10

    public function test_admin_password_reset_gives_the_same_error_for_unknown_and_known_emails(): void
    {
        $known = $this->adminWithRole('super-admin', 'known@example.test');
        $payload = ['token' => 'bad-token', 'password' => 'a-very-long-new-password-1', 'password_confirmation' => 'a-very-long-new-password-1'];

        $this->post('/admin/password/reset', $payload + ['email' => 'nobody@example.test'])->assertSessionHasErrors('email');
        $unknownMessage = session('errors')->first('email');
        $this->post('/admin/password/reset', $payload + ['email' => $known->email])->assertSessionHasErrors('email');

        $this->assertSame($unknownMessage, session('errors')->first('email'));
    }

    public function test_a_deactivated_admin_loses_the_session_even_for_the_security_pages(): void
    {
        $admin = $this->adminWithRole('super-admin', 'soon-gone@example.test');
        $this->login($admin);
        $this->get('/admin/security')->assertOk();

        $admin->forceFill(['is_active' => false])->save();
        $this->app['auth']->forgetGuards();

        $this->get('/admin/security')->assertRedirect(route('admin.login'));
    }

    // ---- helpers

    private function memberWithPhone(string $phone): User
    {
        $member = User::factory()->create(['name' => 'Phone Member', 'status' => 'active']);
        $member->forceFill(['phone_number' => $phone])->save();
        UserProfile::query()->create(['user_id' => $member->id, 'account_type' => 'boy', 'city' => 'Pune']);

        return $member;
    }

    private function adminWithRole(string $slug, string $email): AdminUser
    {
        $admin = AdminUser::query()->create(['name' => 'Admin', 'email' => $email, 'password' => Hash::make(self::PASSWORD), 'is_active' => true]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $slug)->value('id'));

        return $admin;
    }

    /** @param  list<string>  $permissions */
    private function adminWithPermissions(string $email, array $permissions): AdminUser
    {
        $admin = AdminUser::query()->create(['name' => 'Admin', 'email' => $email, 'password' => Hash::make(self::PASSWORD), 'is_active' => true]);
        $role = AdminRole::query()->create(['name' => 'Role '.$email, 'slug' => 'role-'.md5($email)]);
        $role->permissions()->sync(AdminPermission::query()->whereIn('slug', $permissions)->pluck('id'));
        $admin->roles()->attach($role->id);

        return $admin;
    }

    /** @param  list<string>  $permissions */
    private function lowRoleId(array $permissions): int
    {
        $role = AdminRole::query()->create(['name' => 'Low', 'slug' => 'low-'.md5(implode(',', $permissions))]);
        $role->permissions()->sync(AdminPermission::query()->whereIn('slug', $permissions)->pluck('id'));

        return (int) $role->id;
    }

    private function login(AdminUser $admin): void
    {
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD])->assertRedirect();
    }

    /** @param  list<string>  $permissions */
    private function enrolled(string $email, array $permissions): AdminUser
    {
        $admin = $this->adminWithPermissions($email, $permissions);
        $admin->forceFill(['two_factor_secret' => (new Google2FA)->generateSecretKey(32)])->save();
        app(AdminMfaService::class)->confirmEnrolment($admin);

        return $admin->fresh();
    }

    private function verified(AdminUser $admin, int $secondsAgo): void
    {
        $this->actingAsAdmin($admin->fresh())->withSession([
            AdminMfaService::SESSION_VERIFIED_AT => time() - $secondsAgo,
            AdminMfaService::SESSION_EPOCH => AdminMfaService::epochOf($admin->fresh()),
            AdminMfaService::SESSION_LOGIN_EPOCH => AdminMfaService::epochOf($admin->fresh()),
        ]);
    }
}
