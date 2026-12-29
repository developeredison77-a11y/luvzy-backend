<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Events\MemberPageUpdated;
use App\Models\AdminAuditLog;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\AppSetting;
use App\Models\PushDevice;
use App\Models\User;
use App\Services\Admin\AdminMfaService;
use App\Services\AppSettings\AppSettingsService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AdminAppSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const REASON = 'Planned release of the new build.';

    private const URL = 'https://play.google.com/store/apps/details?id=in.luvzy.app';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    /** @param list<string> $permissions */
    private function admin(array $permissions, int $verifiedSecondsAgo = 30): AdminUser
    {
        config(['admin.mfa.enforced' => true]);
        $admin = AdminUser::query()->create(['name' => 'App Settings Admin', 'email' => 'as'.uniqid().'@example.test', 'password' => Hash::make('correct-horse-battery-1'), 'is_active' => true]);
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

    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    public static function validPayloads(): array
    {
        return [
            'version' => ['version', ['android_latest_version' => '1.4.0', 'android_min_version' => '1.2.0', 'android_update_mode' => 'mandatory', 'android_update_enabled' => true, 'android_update_url' => self::URL, 'android_update_message' => 'Please update.', 'reason' => self::REASON]],
            'migration' => ['migration', ['migration_enabled' => true, 'migration_app_name' => 'Luvzy', 'migration_package_id' => 'in.luvzy.app', 'migration_store_url' => self::URL, 'migration_title' => 'We moved', 'migration_description' => 'Install the new app.', 'reason' => self::REASON]],
            'maintenance' => ['maintenance', ['android_maintenance_enabled' => true, 'website_maintenance_enabled' => false, 'maintenance_title' => 'Upgrade', 'maintenance_description' => 'Back soon', 'maintenance_restore_message' => 'About an hour', 'reason' => self::REASON]],
            'banner' => ['banner', ['website_banner_enabled' => true, 'website_banner_text' => 'Get the app', 'website_banner_url' => self::URL, 'website_banner_button_text' => 'Install', 'reason' => self::REASON]],
        ];
    }

    public function test_page_needs_view_permission_and_super_admin_has_it(): void
    {
        $this->admin(['dashboard.view']);
        $this->get('/admin/app-settings')->assertForbidden();

        $this->admin(['app_settings.view']);
        $this->get('/admin/app-settings')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/AppSettings/Index')
            ->where('settings.android_update_mode', 'optional')
            ->where('can.manage', false));

        $super = AdminRole::query()->where('slug', 'super-admin')->firstOrFail();
        self::assertEqualsCanonicalizing(['app_settings.view', 'app_settings.manage'], $super->permissions()->where('module', 'app_settings')->pluck('slug')->all());
        self::assertSame(0, AdminRole::query()->whereIn('slug', ['operations-admin', 'finance-manager', 'customer-support', 'content-moderator', 'analytics-viewer'])->whereHas('permissions', fn ($q) => $q->where('module', 'app_settings'))->count());
    }

    #[DataProvider('validPayloads')]
    public function test_saving_needs_the_manage_permission(string $section, array $payload): void
    {
        $this->admin(['app_settings.view']);

        $this->put("/admin/app-settings/{$section}", $payload)->assertForbidden();
        self::assertSame(0, AdminAuditLog::query()->where('action', "app_settings.{$section}_updated")->count());
    }

    #[DataProvider('validPayloads')]
    public function test_saving_needs_a_recent_mfa_check(string $section, array $payload): void
    {
        $this->admin(['app_settings.view', 'app_settings.manage'], 11 * 60);

        $response = $this->put("/admin/app-settings/{$section}", $payload);

        self::assertContains($response->getStatusCode(), [302, 303, 423]);
        if ($response->getStatusCode() !== 423) {
            self::assertStringContainsString('/admin/mfa/confirm', (string) $response->headers->get('Location'));
        }
        self::assertFalse(AppSetting::current()->migration_enabled);
        self::assertNull(AppSetting::current()->android_latest_version);
    }

    #[DataProvider('validPayloads')]
    public function test_a_valid_save_stores_audits_clears_the_cache_and_broadcasts(string $section, array $payload): void
    {
        $admin = $this->admin(['app_settings.view', 'app_settings.manage']);
        // Prime the public cache, then watch it change.
        $before = $this->getJson('/api/v1/app-status')->assertOk()->json('data');
        Event::fake([MemberPageUpdated::class]);

        $this->put("/admin/app-settings/{$section}", $payload)->assertRedirect()->assertSessionHasNoErrors();

        $row = AppSetting::current();
        self::assertSame($admin->id, $row->updated_by_admin_id);
        $audit = AdminAuditLog::query()->where('action', "app_settings.{$section}_updated")->firstOrFail();
        self::assertSame(self::REASON, $audit->reason);
        self::assertSame($admin->id, $audit->admin_user_id);
        self::assertNotEmpty($audit->before_values);
        self::assertNotEmpty($audit->after_values);
        self::assertArrayNotHasKey('reason', $audit->after_values);

        $after = $this->getJson('/api/v1/app-status')->assertOk()->json('data');
        self::assertNotSame($before, $after);
        self::assertNotNull($after['updated_at']);

        foreach (['boy', 'girl'] as $audience) {
            Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === 0
                && $event->audienceRole === $audience && $event->resources === ['app_status'] && $event->immediate);
        }
    }

    public function test_a_section_save_leaves_the_other_sections_alone(): void
    {
        $this->admin(['app_settings.manage']);
        AppSetting::current()->forceFill(['website_banner_enabled' => true, 'website_banner_text' => 'Keep me', 'website_banner_url' => self::URL, 'website_banner_button_text' => 'Go'])->save();

        $this->put('/admin/app-settings/version', self::validPayloads()['version'][1])->assertRedirect()->assertSessionHasNoErrors();

        $row = AppSetting::current();
        self::assertSame('Keep me', $row->website_banner_text);
        self::assertSame('1.4.0', $row->android_latest_version);
    }

    public function test_a_reason_is_required_and_plain_text(): void
    {
        $this->admin(['app_settings.manage']);
        $this->withoutMiddleware(ThrottleRequests::class);
        $payload = self::validPayloads()['version'][1];

        $this->put('/admin/app-settings/version', [...$payload, 'reason' => ''])->assertSessionHasErrors('reason');
        $this->put('/admin/app-settings/version', [...$payload, 'reason' => '<b>x</b>'])->assertSessionHasErrors('reason');
        self::assertNull(AppSetting::current()->android_latest_version);
    }

    public function test_version_validation(): void
    {
        $this->admin(['app_settings.manage']);
        $this->withoutMiddleware(ThrottleRequests::class);
        $ok = self::validPayloads()['version'][1];

        foreach ([['android_latest_version', '1.2'], ['android_latest_version', '1.2.3.4'], ['android_latest_version', 'v1.2.3'], ['android_latest_version', '12345.0.0'], ['android_min_version', '1.x.0'], ['android_update_mode', 'forced']] as [$field, $value]) {
            $this->put('/admin/app-settings/version', [...$ok, $field => $value])->assertSessionHasErrors($field);
        }
        // minimum above latest
        $this->put('/admin/app-settings/version', [...$ok, 'android_latest_version' => '1.0.0', 'android_min_version' => '1.0.1'])->assertSessionHasErrors('android_min_version');
        // numeric, not string, comparison
        $this->put('/admin/app-settings/version', [...$ok, 'android_latest_version' => '1.10.0', 'android_min_version' => '1.9.0'])->assertSessionHasNoErrors();
        // a version needs a store link
        $this->put('/admin/app-settings/version', [...$ok, 'android_update_url' => null])->assertSessionHasErrors('android_update_url');
        // nothing set at all is fine (clears the gate)
        $this->put('/admin/app-settings/version', ['android_latest_version' => null, 'android_min_version' => null, 'android_update_url' => null, 'android_update_message' => null, 'android_update_mode' => 'optional', 'android_update_enabled' => true, 'reason' => self::REASON])->assertSessionHasNoErrors();
        self::assertNull(AppSetting::current()->android_latest_version);
    }

    public function test_the_update_toggle_is_saved_audited_and_validated(): void
    {
        $this->admin(['app_settings.view', 'app_settings.manage']);
        $payload = self::validPayloads()['version'][1];

        $this->put('/admin/app-settings/version', [...$payload, 'android_update_enabled' => false])->assertRedirect()->assertSessionHasNoErrors();
        self::assertFalse(AppSetting::current()->android_update_enabled);
        self::assertSame('1.4.0', AppSetting::current()->android_latest_version);
        $audit = AdminAuditLog::query()->where('action', 'app_settings.version_updated')->latest('id')->firstOrFail();
        self::assertTrue($audit->before_values['android_update_enabled']);
        self::assertFalse($audit->after_values['android_update_enabled']);
        $this->getJson('/api/v1/app-status')->assertJsonPath('data.android.update.enabled', false)->assertJsonPath('data.android.update.latest_version', null);

        $this->put('/admin/app-settings/version', [...$payload, 'android_update_enabled' => 'maybe'])->assertSessionHasErrors('android_update_enabled');
        $without = $payload;
        unset($without['android_update_enabled']);
        $this->put('/admin/app-settings/version', $without)->assertSessionHasErrors('android_update_enabled');

        $this->put('/admin/app-settings/version', [...$payload, 'android_update_enabled' => '1'])->assertSessionHasNoErrors();
        self::assertTrue(AppSetting::current()->android_update_enabled);
    }

    public function test_toggle_and_update_type_survive_a_reload_and_leave_the_other_settings_alone(): void
    {
        $this->admin(['app_settings.view', 'app_settings.manage']);
        $payload = self::validPayloads()['version'][1];
        $this->put('/admin/app-settings/maintenance', [...self::validPayloads()['maintenance'][1]])->assertSessionHasNoErrors();
        $maintenanceBefore = AppSetting::current()->only(['android_maintenance_enabled', 'maintenance_title']);

        foreach ([[false, 'optional'], [true, 'optional'], [false, 'mandatory'], [true, 'mandatory']] as [$enabled, $mode]) {
            $this->put('/admin/app-settings/version', [...$payload, 'android_update_enabled' => $enabled, 'android_update_mode' => $mode])->assertRedirect()->assertSessionHasNoErrors();

            $this->get('/admin/app-settings')->assertOk()->assertInertia(fn ($page) => $page
                ->where('settings.android_update_enabled', $enabled)
                ->where('settings.android_update_mode', $mode)
                // Switching off keeps the saved versions and link.
                ->where('settings.android_latest_version', '1.4.0')
                ->where('settings.android_min_version', '1.2.0')
                ->where('settings.android_update_url', $payload['android_update_url']));

            $update = $this->getJson('/api/v1/app-status')->json('data.android.update');
            self::assertSame($enabled, $update['enabled']);
            self::assertSame($mode, $update['mode']);
            self::assertSame($enabled ? '1.4.0' : null, $update['latest_version']);
            self::assertSame($enabled && $mode === 'mandatory' ? '1.2.0' : null, $update['minimum_version']);
        }

        self::assertSame($maintenanceBefore, AppSetting::current()->only(['android_maintenance_enabled', 'maintenance_title']));
    }

    public function test_the_page_suggests_the_newest_installed_version_without_replacing_a_saved_one(): void
    {
        $this->admin(['app_settings.view']);
        $this->get('/admin/app-settings')->assertInertia(fn ($page) => $page->where('suggestedLatestVersion', null)->where('suggestedLatestVersionMembers', 0)->where('settings.android_update_enabled', true));

        foreach (['1.9.0' => 3, '1.10.0' => 3, '9999.0.0' => 1] as $version => $members) {
            for ($i = 0; $i < $members; $i++) {
                $user = User::factory()->create();
                PushDevice::query()->create(['user_id' => $user->id, 'personal_access_token_id' => $user->createToken('app')->accessToken->id, 'fid' => 'fid_'.bin2hex(random_bytes(10)), 'platform' => 'android', 'app_version' => $version, 'last_seen_at' => now()]);
            }
        }
        Cache::forget(AppSettingsService::SUGGESTION_CACHE_KEY);
        $this->get('/admin/app-settings')->assertInertia(fn ($page) => $page->where('suggestedLatestVersion', '1.10.0')->where('suggestedLatestVersionMembers', 3)->where('settings.android_latest_version', null));

        AppSetting::current()->forceFill(['android_latest_version' => '1.5.0'])->save();
        $this->get('/admin/app-settings')->assertInertia(fn ($page) => $page->where('suggestedLatestVersion', '1.10.0')->where('settings.android_latest_version', '1.5.0'));
    }

    public function test_the_store_link_is_required_only_while_the_update_feature_is_on(): void
    {
        $this->admin(['app_settings.view', 'app_settings.manage']);
        $this->withoutMiddleware(ThrottleRequests::class);
        $ok = self::validPayloads()['version'][1];

        $this->put('/admin/app-settings/version', [...$ok, 'android_update_enabled' => true, 'android_update_url' => null])->assertSessionHasErrors('android_update_url');
        $this->put('/admin/app-settings/version', [...$ok, 'android_update_enabled' => false, 'android_update_url' => null])->assertSessionHasNoErrors();
        self::assertFalse(AppSetting::current()->android_update_enabled);
        // A given link is still validated while off.
        $this->put('/admin/app-settings/version', [...$ok, 'android_update_enabled' => false, 'android_update_url' => 'https://evil.com/x'])->assertSessionHasErrors('android_update_url');
    }

    public function test_store_urls_are_strictly_validated(): void
    {
        $this->admin(['app_settings.manage']);
        $this->withoutMiddleware(ThrottleRequests::class);
        $ok = self::validPayloads()['banner'][1];

        foreach ([
            'http://play.google.com/store/apps/details?id=in.luvzy.app',
            'https://play.google.com.evil.com/store/apps/details?id=in.luvzy.app',
            'https://evil.com/store/apps/details?id=in.luvzy.app',
            'https://user@play.google.com/store/apps/details?id=in.luvzy.app',
            'https://play.google.com:8443/store/apps/details?id=in.luvzy.app',
            'https://play.google.com/store/apps/details/x?id=in.luvzy.app',
            'https://play.google.com/store/apps?id=in.luvzy.app',
            'https://play.google.com/store/apps/details',
            'https://play.google.com/store/apps/details?id=Luvzy',
            'https://play.google.com/store/apps/details?id=luvzy',
            'https://play.google.com/store/apps/details?id[]=in.luvzy.app',
            'javascript:alert(1)',
            'https://play.google.com/store/apps/details?id=in.luvzy.app&x=<script>',
            'play.google.com/store/apps/details?id=in.luvzy.app',
        ] as $url) {
            $this->put('/admin/app-settings/banner', [...$ok, 'website_banner_url' => $url])->assertSessionHasErrors('website_banner_url');
        }
        $this->put('/admin/app-settings/banner', [...$ok, 'website_banner_url' => 'https://play.google.com/store/apps/details?id=in.luvzy.app&hl=en_IN'])->assertSessionHasNoErrors();
    }

    public function test_migration_validation(): void
    {
        $this->admin(['app_settings.manage']);
        $this->withoutMiddleware(ThrottleRequests::class);
        $ok = self::validPayloads()['migration'][1];

        // package id must equal the link's id
        $this->put('/admin/app-settings/migration', [...$ok, 'migration_package_id' => 'in.other.app'])->assertSessionHasErrors('migration_package_id');
        $this->put('/admin/app-settings/migration', [...$ok, 'migration_package_id' => 'Not A Package'])->assertSessionHasErrors('migration_package_id');
        // copy is required while enabled
        foreach (['migration_app_name', 'migration_package_id', 'migration_store_url', 'migration_title', 'migration_description'] as $field) {
            $this->put('/admin/app-settings/migration', [...$ok, $field => null])->assertSessionHasErrors($field);
        }
        $this->put('/admin/app-settings/migration', [...$ok, 'migration_title' => '<script>x</script>'])->assertSessionHasErrors('migration_title');
        $this->put('/admin/app-settings/migration', [...$ok, 'migration_title' => str_repeat('a', 121)])->assertSessionHasErrors('migration_title');
        $this->put('/admin/app-settings/migration', [...$ok, 'migration_description' => str_repeat('a', 1001)])->assertSessionHasErrors('migration_description');
        // disabled: copy is optional
        $this->put('/admin/app-settings/migration', ['migration_enabled' => false, 'reason' => self::REASON])->assertSessionHasNoErrors();
        self::assertFalse(AppSetting::current()->migration_enabled);
    }

    public function test_maintenance_and_banner_copy_is_required_when_switched_on(): void
    {
        $this->admin(['app_settings.manage']);
        $this->withoutMiddleware(ThrottleRequests::class);

        foreach (['android_maintenance_enabled', 'website_maintenance_enabled'] as $flag) {
            $this->put('/admin/app-settings/maintenance', ['android_maintenance_enabled' => false, 'website_maintenance_enabled' => false, $flag => true, 'reason' => self::REASON])
                ->assertSessionHasErrors(['maintenance_title', 'maintenance_description', 'maintenance_restore_message']);
        }
        $this->put('/admin/app-settings/maintenance', ['android_maintenance_enabled' => false, 'website_maintenance_enabled' => false, 'reason' => self::REASON])->assertSessionHasNoErrors();

        $this->put('/admin/app-settings/banner', ['website_banner_enabled' => true, 'reason' => self::REASON])
            ->assertSessionHasErrors(['website_banner_text', 'website_banner_url', 'website_banner_button_text']);
        $this->put('/admin/app-settings/banner', ['website_banner_enabled' => false, 'reason' => self::REASON])->assertSessionHasNoErrors();
    }

    public function test_an_invalid_save_changes_nothing_and_sends_nothing(): void
    {
        $this->admin(['app_settings.manage']);
        Event::fake([MemberPageUpdated::class]);

        $this->put('/admin/app-settings/banner', [...self::validPayloads()['banner'][1], 'website_banner_url' => 'https://evil.example/x'])->assertSessionHasErrors();

        self::assertFalse(AppSetting::current()->website_banner_enabled);
        self::assertSame(0, AdminAuditLog::query()->where('action', 'like', 'app_settings.%')->count());
        Event::assertNotDispatched(MemberPageUpdated::class);
    }

    public function test_saves_are_limited_to_ten_a_minute(): void
    {
        $this->admin(['app_settings.manage']);
        $payload = self::validPayloads()['version'][1];

        for ($i = 0; $i < 10; $i++) {
            $this->put('/admin/app-settings/version', $payload)->assertRedirect();
        }

        $this->put('/admin/app-settings/version', $payload)->assertStatus(429);
    }
}
