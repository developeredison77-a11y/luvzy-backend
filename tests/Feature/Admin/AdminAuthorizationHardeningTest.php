<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\HostCallPlan;
use App\Models\NotificationTemplate;
use App\Models\StorySetting;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Admin\AdminMfaService;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Regression tests for the admin authorization audit (SEC-A-01, -02, -04, -05). MFA is enforced here, with a controlled step-up age. */
final class AdminAuthorizationHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const REASON = 'Authorization hardening regression.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->seed(HostCallPlanSeeder::class);
        config(['admin.mfa.enforced' => true]);
    }

    /** @param list<string> $permissions */
    private function admin(array $permissions, int $verifiedSecondsAgo): AdminUser
    {
        $admin = AdminUser::query()->create(['name' => 'Hardening Admin', 'email' => 'hardening'.uniqid().'@example.test', 'password' => Hash::make('correct-horse-battery-1'), 'is_active' => true]);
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

    private function assertStepUpRequired($response): void
    {
        $this->assertContains($response->getStatusCode(), [302, 303, 423]);
        if ($response->getStatusCode() !== 423) {
            $response->assertRedirect();
            $this->assertStringContainsString('/admin/mfa/confirm', (string) $response->headers->get('Location'));
        }
    }

    /** @return array<string, mixed> */
    private function templatePayload(): array
    {
        return ['title' => 'Missed call', 'message' => 'You missed a call from {caller_name}.', 'reason' => self::REASON];
    }

    // SEC-A-01

    public function test_editing_an_automatic_template_needs_the_automatic_permission(): void
    {
        $this->seed(NotificationTemplateSeeder::class);
        $automatic = NotificationTemplate::query()->where('kind', NotificationTemplate::KIND_AUTOMATIC)->firstOrFail();
        $before = $automatic->message;
        $this->admin(['notifications.templates.manage'], 30);

        $this->patch('/admin/notification-templates/'.$automatic->id, $this->templatePayload())->assertForbidden();
        $this->assertSame($before, $automatic->fresh()->message);
    }

    public function test_editing_an_automatic_template_with_both_permissions_needs_fresh_mfa(): void
    {
        $this->seed(NotificationTemplateSeeder::class);
        $automatic = NotificationTemplate::query()->where('kind', NotificationTemplate::KIND_AUTOMATIC)->firstOrFail();
        $before = $automatic->message;
        $this->admin(['notifications.templates.manage', 'notifications.automatic.manage'], 11 * 60);

        $this->assertStepUpRequired($this->patch('/admin/notification-templates/'.$automatic->id, $this->templatePayload()));
        $this->assertSame($before, $automatic->fresh()->message);

        $this->admin(['notifications.templates.manage', 'notifications.automatic.manage'], 30);
        $this->patch('/admin/notification-templates/'.$automatic->id, $this->templatePayload())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('You missed a call from {caller_name}.', $automatic->fresh()->message);
    }

    public function test_a_campaign_template_edit_needs_only_the_templates_permission_and_fresh_mfa(): void
    {
        $template = NotificationTemplate::query()->create([
            'channel' => 'in_app', 'kind' => NotificationTemplate::KIND_CAMPAIGN, 'category' => 'custom', 'purpose' => NotificationTemplate::PURPOSE_PROMOTIONAL,
            'title' => 'Old', 'message' => 'Old message', 'enabled' => true,
        ]);
        $payload = ['title' => 'Offer', 'message' => 'Hello {name}, new offer.', 'reason' => self::REASON];
        $this->admin(['notifications.templates.manage'], 11 * 60);
        $this->assertStepUpRequired($this->patch('/admin/notification-templates/'.$template->id, $payload));
        $this->assertSame('Old message', $template->fresh()->message);

        $this->admin(['notifications.templates.manage'], 30);
        $this->patch('/admin/notification-templates/'.$template->id, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Hello {name}, new offer.', $template->fresh()->message);
    }

    public function test_template_store_and_image_upload_need_fresh_mfa(): void
    {
        Storage::fake();
        $this->admin(['notifications.templates.manage'], 11 * 60);

        $this->assertStepUpRequired($this->post('/admin/notification-templates', $this->templatePayload()));
        $this->assertStepUpRequired($this->postJson('/admin/notification-images', ['image' => UploadedFile::fake()->image('a.png', 100, 100)]));
        $this->assertSame(0, NotificationTemplate::query()->count());
    }

    // SEC-A-02

    public function test_changing_the_host_plan_through_the_member_edit_form_needs_fresh_mfa(): void
    {
        $girl = $this->girl();
        // Moving down to the entry plan is always eligible, so the only gate under test is the step-up.
        $premium = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $this->admin(['users.view', 'users.update', 'users.profile.view'], 11 * 60);

        $this->assertStepUpRequired($this->patch('/admin/users/'.$girl->id, ['host_call_plan_id' => $premium->id, 'reason' => self::REASON]));
        $this->assertStepUpRequired($this->patch('/admin/users/'.$girl->id, ['is_paid_host' => false, 'reason' => self::REASON]));
        $girl->refresh();
        $this->assertNotSame($premium->id, $girl->host_call_plan_id);
        $this->assertTrue($girl->is_paid_host);

        $this->admin(['users.view', 'users.update', 'users.profile.view'], 30);
        $this->patch('/admin/users/'.$girl->id, ['host_call_plan_id' => $premium->id, 'reason' => self::REASON])->assertSessionHasNoErrors();
        $this->assertSame($premium->id, $girl->fresh()->host_call_plan_id);
    }

    public function test_an_edit_without_a_plan_change_needs_no_step_up(): void
    {
        $girl = $this->girl();
        $this->admin(['users.view', 'users.update', 'users.profile.view'], 11 * 60);

        // Same plan and same paid flag as stored, and the form says it loaded exactly those: not a pricing change.
        $this->patch('/admin/users/'.$girl->id, [
            'host_call_plan_id' => $girl->host_call_plan_id, 'is_paid_host' => true, 'bio' => 'New bio',
            'expected' => ['host_call_plan_id' => $girl->host_call_plan_id, 'is_paid_host' => true, 'bio' => 'Old bio'], 'reason' => self::REASON,
        ])->assertRedirect(route('admin.users.show', $girl))->assertSessionHasNoErrors();
        $this->assertSame('New bio', $girl->fresh()->profile->bio);

        // Saving only the bio (the Edit page sends no plan fields when they did not change) needs no step-up either.
        $this->patch('/admin/users/'.$girl->id, ['bio' => 'Newer bio', 'expected' => ['bio' => 'New bio'], 'reason' => self::REASON])
            ->assertRedirect(route('admin.users.show', $girl))->assertSessionHasNoErrors();
    }

    public function test_plan_fields_submitted_without_a_matching_expected_value_need_fresh_mfa(): void
    {
        $girl = $this->girl();
        $this->admin(['users.view', 'users.update', 'users.profile.view'], 11 * 60);

        // Equal to the route-bound member but nothing proves it was not changed by another admin before the lock.
        $this->assertStepUpRequired($this->patch('/admin/users/'.$girl->id, ['host_call_plan_id' => $girl->host_call_plan_id, 'bio' => 'New bio', 'reason' => self::REASON]));
        $this->assertStepUpRequired($this->patch('/admin/users/'.$girl->id, ['is_paid_host' => true, 'bio' => 'New bio', 'reason' => self::REASON]));
        $this->assertStepUpRequired($this->patch('/admin/users/'.$girl->id, [
            'host_call_plan_id' => $girl->host_call_plan_id, 'bio' => 'New bio', 'expected' => ['bio' => 'Old bio'], 'reason' => self::REASON,
        ]));
        $this->assertSame('Old bio', $girl->fresh()->profile->bio);
    }

    // SEC-A-04

    public function test_turning_off_story_media_review_needs_fresh_mfa(): void
    {
        $settings = StorySetting::current()->only([
            'enabled', 'media_review_required', 'expiration_days', 'max_image_size_kb', 'max_video_size_kb',
            'max_video_duration_seconds', 'daily_submission_limit', 'comments_enabled', 'reactions_enabled',
        ]);
        $payload = [...$settings, 'media_review_required' => false];
        StorySetting::current()->forceFill(['media_review_required' => true])->save();

        $this->admin(['stories.settings.manage'], 11 * 60);
        $this->assertStepUpRequired($this->put('/admin/stories/settings', $payload));
        $this->assertTrue((bool) StorySetting::current()->media_review_required);

        $this->admin(['stories.settings.manage'], 30);
        $this->put('/admin/stories/settings', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse((bool) StorySetting::current()->media_review_required);
    }

    // SEC-A-05

    public function test_scoped_audit_viewer_shows_each_module_to_its_owning_permission(): void
    {
        $actor = $this->admin(['audit_logs.view', 'host_plans.manage', 'gifts.settings.manage', 'coin_revenue.manage'], 30);
        foreach (['host_plans.updated', 'gifts.catalog.updated', 'coin_revenue.settings_updated', 'spotlight.settings_updated', 'accounts_analytics.exported', 'users.suspend'] as $action) {
            AdminAuditLog::query()->create(['admin_user_id' => $actor->id, 'action' => $action, 'result' => 'succeeded']);
        }

        $this->get('/admin/audit-logs?from='.now()->toDateString().'&to='.now()->toDateString())->assertOk()->assertInertia(fn ($page) => $page
            ->where('scope', 'finance')
            ->has('logs.data', 3));

        $this->admin(['audit_logs.view', 'spotlight.view', 'accounts_analytics.view'], 30);
        $this->get('/admin/audit-logs?from='.now()->toDateString().'&to='.now()->toDateString())->assertOk()->assertInertia(fn ($page) => $page
            ->has('logs.data', 2)
            ->where('logs.data.0.action', fn (string $a): bool => in_array($a, ['spotlight.settings_updated', 'accounts_analytics.exported'], true)));
    }

    public function test_audit_scope_lists_every_module_the_viewer_has_and_underscore_is_not_a_wildcard(): void
    {
        $actor = $this->admin(['audit_logs.view', 'wallets.view', 'spotlight.view', 'accounts_analytics.view', 'host_plans.manage'], 30);
        foreach (['wallets.adjusted', 'spotlight.settings_updated', 'accounts_analytics.exported', 'host_plans.updated', 'hostXplans.updated', 'accountsXanalytics.exported'] as $action) {
            AdminAuditLog::query()->create(['admin_user_id' => $actor->id, 'action' => $action, 'result' => 'succeeded']);
        }

        $this->get('/admin/audit-logs?from='.now()->toDateString().'&to='.now()->toDateString())->assertOk()->assertInertia(fn ($page) => $page
            ->where('scope', 'finance-and-accounts analytics-and-spotlight')
            ->has('logs.data', 4)
            ->where('logs.data', fn ($rows): bool => collect($rows)->pluck('action')->sort()->values()->all() === ['accounts_analytics.exported', 'host_plans.updated', 'spotlight.settings_updated', 'wallets.adjusted']));
    }

    private function girl(): User
    {
        $plan = HostCallPlan::query()->where('slug', 'standard')->firstOrFail();
        $user = User::factory()->create(['video_call_enabled' => true, 'audio_call_enabled' => true, 'chat_enabled' => true, 'is_paid_host' => true, 'host_call_plan_id' => $plan->id]);
        UserProfile::query()->create(['user_id' => $user->id, 'account_type' => 'girl', 'city' => 'Pune', 'bio' => 'Old bio']);

        return $user;
    }
}
