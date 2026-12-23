<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Referrals;

use App\Models\AdminAuditLog;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\Referral;
use App\Models\ReferralReward;
use App\Models\ReferralSetting;
use App\Services\Admin\AdminMfaService;
use App\Services\Referrals\ReferralRewardService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Referrals\Concerns\ReferralFixtures;
use Tests\TestCase;

/** Permissions, role seeding and the recent-MFA step-up of the admin referral routes. */
final class ReferralAdminAccessTest extends TestCase
{
    use ReferralFixtures;
    use RefreshDatabase;

    private const NOTE = 'Checked the payments and the friend; decision recorded.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->setUpReferrals();
    }

    /** A signed-in admin with exactly these permissions, MFA enforced, last verified $verifiedSecondsAgo seconds ago. @param list<string> $permissions */
    private function stepUpAdmin(array $permissions, int $verifiedSecondsAgo): AdminUser
    {
        config(['admin.mfa.enforced' => true]);
        $admin = AdminUser::query()->create(['name' => 'Referral Step Up', 'email' => 'step'.uniqid().'@example.test', 'password' => Hash::make('correct-horse-battery-1'), 'is_active' => true]);
        $admin->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()->subDay()])->save();
        $role = AdminRole::query()->create(['slug' => 'role-'.uniqid(), 'name' => 'Custom', 'description' => 'Test role']);
        $role->permissions()->attach(AdminPermission::query()->whereIn('slug', $permissions)->pluck('id')->all());
        $admin->roles()->attach($role->id);
        $admin = $admin->fresh();
        $this->actingAsAdmin($admin)->withSession([
            AdminMfaService::SESSION_VERIFIED_AT => time() - $verifiedSecondsAgo,
            AdminMfaService::SESSION_EPOCH => AdminMfaService::epochOf($admin),
            AdminMfaService::SESSION_LOGIN_EPOCH => AdminMfaService::epochOf($admin),
        ]);

        return $admin;
    }

    /** @return array{0: Referral, 1: ReferralReward} a reward held for review */
    private function held(): array
    {
        $this->settings(['monthly_cap' => 0]);
        $referral = $this->referral();
        $this->paid($referral->referred, 50000);
        $this->assertSame(ReferralRewardService::HELD, $this->evaluate($referral));

        return [$referral, $this->reward($referral)];
    }

    private function assertStepUpRequired($response): void
    {
        $this->assertContains($response->getStatusCode(), [302, 303, 423]);
        if ($response->getStatusCode() !== 423) {
            $this->assertStringContainsString('/admin/mfa/confirm', (string) $response->headers->get('Location'));
        }
    }

    public function test_seeder_gives_finance_manager_and_super_admin_the_referral_permissions_and_nobody_else(): void
    {
        foreach (['referrals.view', 'referrals.manage', 'referrals.settings.manage'] as $slug) {
            $this->assertSame('referrals', AdminPermission::query()->where('slug', $slug)->value('module'));
            foreach (['finance-manager', 'super-admin'] as $role) {
                $this->assertTrue(AdminRole::query()->where('slug', $role)->firstOrFail()->permissions()->where('slug', $slug)->exists(), "$role needs $slug");
            }
            foreach (['operations-admin', 'customer-support', 'content-moderator', 'analytics-viewer'] as $role) {
                $this->assertFalse(AdminRole::query()->where('slug', $role)->firstOrFail()->permissions()->where('slug', $slug)->exists(), "$role must not have $slug");
            }
        }
    }

    public function test_roles_without_the_view_permission_cannot_open_any_referral_page_or_action(): void
    {
        [$referral, $reward] = $this->held();
        $this->loginAs('customer-support');

        $this->get('/admin/referrals')->assertForbidden();
        $this->get('/admin/referrals/'.$referral->id)->assertForbidden();
        $this->post('/admin/referrals/rewards/'.$reward->id.'/approve', ['note' => self::NOTE])->assertForbidden();
        $this->post('/admin/referrals/'.$referral->id.'/notes', ['note' => self::NOTE])->assertForbidden();
        $this->patch('/admin/referrals/settings', ['rewards_enabled' => true, 'monthly_cap' => 5, 'lifetime_cap' => null, 'hold_on_strong_risk' => true])->assertForbidden();
        $this->assertSame(ReferralReward::PENDING_REVIEW, $reward->fresh()->status);
    }

    public function test_a_viewer_can_read_but_cannot_act_or_change_settings(): void
    {
        [$referral, $reward] = $this->held();
        $this->loginWithPermissions(['referrals.view'], 'viewer@referrals.example.test');

        $this->get('/admin/referrals')->assertOk()->assertInertia(fn ($page) => $page->where('can.settings', false));
        $this->get('/admin/referrals/'.$referral->id)->assertOk()->assertInertia(fn ($page) => $page->where('can.manage', false));
        $this->post('/admin/referrals/rewards/'.$reward->id.'/approve', ['note' => self::NOTE])->assertForbidden();
        $this->post('/admin/referrals/rewards/'.$reward->id.'/void', ['note' => self::NOTE])->assertForbidden();
        $this->post('/admin/referrals/rewards/'.$reward->id.'/resolve-case', ['note' => self::NOTE])->assertForbidden();
        $this->post('/admin/referrals/'.$referral->id.'/review')->assertForbidden();
        $this->post('/admin/referrals/'.$referral->id.'/notes', ['note' => self::NOTE])->assertForbidden();
        $this->post('/admin/referrals/codes/'.$referral->code->id.'/active', ['active' => false, 'note' => self::NOTE])->assertForbidden();
        $this->patch('/admin/referrals/settings', ['rewards_enabled' => false, 'monthly_cap' => 5, 'lifetime_cap' => null, 'hold_on_strong_risk' => true])->assertForbidden();

        $this->assertSame(ReferralReward::PENDING_REVIEW, $reward->fresh()->status);
        $this->assertTrue($referral->code->fresh()->is_active);
        $this->assertSame(0, ReferralSetting::current()->monthly_cap);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'like', 'referrals.%')->count());
    }

    public function test_managing_rewards_does_not_include_the_settings_permission(): void
    {
        $this->loginWithPermissions(['referrals.view', 'referrals.manage'], 'manager@referrals.example.test');

        $this->patch('/admin/referrals/settings', ['rewards_enabled' => false, 'monthly_cap' => 5, 'lifetime_cap' => null, 'hold_on_strong_risk' => true])->assertForbidden();
        $this->assertTrue(ReferralSetting::current()->rewards_enabled);
    }

    public function test_every_referral_write_route_needs_a_recent_identity_check(): void
    {
        [$referral, $reward] = $this->held();
        $this->stepUpAdmin(['dashboard.view', 'referrals.view', 'referrals.manage', 'referrals.settings.manage'], 3600);
        $code = $referral->code;

        $this->assertStepUpRequired($this->post('/admin/referrals/rewards/'.$reward->id.'/approve', ['note' => self::NOTE]));
        $this->assertStepUpRequired($this->post('/admin/referrals/rewards/'.$reward->id.'/void', ['note' => self::NOTE]));
        $this->assertStepUpRequired($this->post('/admin/referrals/rewards/'.$reward->id.'/resolve-case', ['note' => self::NOTE]));
        $this->assertStepUpRequired($this->post('/admin/referrals/'.$referral->id.'/review'));
        $this->assertStepUpRequired($this->post('/admin/referrals/'.$referral->id.'/notes', ['note' => self::NOTE]));
        $this->assertStepUpRequired($this->post('/admin/referrals/codes/'.$code->id.'/active', ['active' => false, 'note' => self::NOTE]));
        $this->assertStepUpRequired($this->patch('/admin/referrals/settings', ['rewards_enabled' => false, 'monthly_cap' => 5, 'lifetime_cap' => null, 'hold_on_strong_risk' => true]));

        $this->assertSame(ReferralReward::PENDING_REVIEW, $reward->fresh()->status);
        $this->assertSame(0, $this->coins($referral->referrer));
        $this->assertTrue($code->fresh()->is_active);
        $this->assertSame(0, ReferralSetting::current()->monthly_cap);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'like', 'referrals.%')->count());
        $this->get('/admin/referrals')->assertOk();
    }

    public function test_approve_with_a_recent_identity_check_credits_once_and_is_audited(): void
    {
        [$referral, $reward] = $this->held();
        $admin = $this->stepUpAdmin(['dashboard.view', 'referrals.view', 'referrals.manage'], 30);

        $this->post('/admin/referrals/rewards/'.$reward->id.'/approve', ['note' => self::NOTE])->assertRedirect()->assertSessionHas('success');
        $this->postJson('/admin/referrals/rewards/'.$reward->id.'/approve', ['note' => self::NOTE])->assertStatus(422);

        $this->assertSame(ReferralReward::CREDITED, $reward->fresh()->status);
        $this->assertSame(500, $this->coins($referral->referrer));
        $this->assertSame($admin->id, AdminAuditLog::query()->where('action', 'referrals.reward.approved')->where('result', 'succeeded')->sole()->admin_user_id);
        $this->assertSame('not_pending_review', AdminAuditLog::query()->where('action', 'referrals.reward.approved')->where('result', 'failed')->sole()->after_values['refused']);
    }

    public function test_the_audit_log_page_shows_referral_events_to_a_referral_viewer(): void
    {
        [, $reward] = $this->held();
        $this->loginAs('finance-manager');
        $this->post('/admin/referrals/rewards/'.$reward->id.'/void', ['note' => self::NOTE])->assertRedirect();

        $this->get('/admin/audit-logs')->assertOk()->assertInertia(fn ($page) => $page
            ->where('logs.data', fn ($rows) => collect($rows)->contains(fn ($row) => $row['action'] === 'referrals.reward.voided')));
    }
}
