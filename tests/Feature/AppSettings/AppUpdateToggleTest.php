<?php

declare(strict_types=1);

namespace Tests\Feature\AppSettings;

use App\Models\AppSetting;
use App\Models\PushDevice;
use App\Models\User;
use App\Services\AppSettings\AppSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The ON/OFF switch of the app update feature: payload, server gate and the "newest installed version" suggestion. */
final class AppUpdateToggleTest extends TestCase
{
    use RefreshDatabase;

    private const MOBILE = '/api/mobile/v1';

    private function settings(array $values): void
    {
        AppSetting::current()->forceFill($values)->save();
        app(AppSettingsService::class)->forget();
    }

    private function gate(string $mode, bool $enabled): void
    {
        $this->settings([
            'android_latest_version' => '2.0.0', 'android_min_version' => '1.5.0', 'android_update_mode' => $mode, 'android_update_enabled' => $enabled,
            'android_update_message' => 'Please update', 'android_update_url' => 'https://play.google.com/store/apps/details?id=in.luvzy.app',
        ]);
    }

    /** One device per member, so N calls with the same version are N distinct members. */
    private function device(string $version, ?\DateTimeInterface $seen = null, ?User $user = null): void
    {
        $user ??= User::factory()->create();
        $token = $user->createToken('app')->accessToken;
        PushDevice::query()->create(['user_id' => $user->id, 'personal_access_token_id' => $token->id, 'fid' => 'fid_'.bin2hex(random_bytes(10)), 'platform' => 'android', 'app_version' => $version, 'last_seen_at' => $seen ?? now()]);
    }

    private function members(string $version, int $count, ?\DateTimeInterface $seen = null): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->device($version, $seen);
        }
    }

    private function suggestion(): ?array
    {
        Cache::forget(AppSettingsService::SUGGESTION_CACHE_KEY);

        return app(AppSettingsService::class)->installedVersionSuggestion();
    }

    public function test_the_existing_row_is_enabled_after_the_migration(): void
    {
        self::assertTrue(AppSetting::current()->android_update_enabled);
        self::assertTrue($this->getJson(self::MOBILE.'/app-status')->assertOk()->json('data.android.update.enabled'));
    }

    public function test_the_payload_carries_enabled_and_the_versions_when_on(): void
    {
        $this->gate('mandatory', true);

        $update = $this->getJson(self::MOBILE.'/app-status')->assertOk()->json('data.android.update');

        self::assertSame(['enabled' => true, 'latest_version' => '2.0.0', 'minimum_version' => '1.5.0', 'mode' => 'mandatory', 'store_url' => 'https://play.google.com/store/apps/details?id=in.luvzy.app', 'message' => 'Please update'], $update);
    }

    public function test_the_payload_nulls_both_versions_when_off_and_keeps_the_rest(): void
    {
        $this->gate('mandatory', false);

        $update = $this->getJson(self::MOBILE.'/app-status')->assertOk()->json('data.android.update');

        self::assertSame(['enabled' => false, 'latest_version' => null, 'minimum_version' => null, 'mode' => 'mandatory', 'store_url' => 'https://play.google.com/store/apps/details?id=in.luvzy.app', 'message' => 'Please update'], $update);
        // The configuration itself is preserved for when it is switched on again.
        self::assertSame('2.0.0', AppSetting::current()->android_latest_version);
    }

    public function test_off_means_no_426_even_below_the_minimum_or_a_mandatory_latest(): void
    {
        foreach (['optional', 'mandatory'] as $mode) {
            $this->gate($mode, false);
            $this->withHeader('X-App-Version', '0.1.0')->getJson(self::MOBILE.'/documents/terms')->assertStatus(404);
        }
    }

    public function test_on_the_update_type_decides_the_426(): void
    {
        // Optional never blocks, not even below the minimum version.
        $this->gate('optional', true);
        $this->withHeader('X-App-Version', '1.4.0')->getJson(self::MOBILE.'/documents/terms')->assertStatus(404);
        $this->withHeader('X-App-Version', '1.6.0')->getJson(self::MOBILE.'/documents/terms')->assertStatus(404);

        $this->gate('mandatory', true);
        $this->withHeader('X-App-Version', '1.4.0')->getJson(self::MOBILE.'/documents/terms')->assertStatus(426);
        $this->withHeader('X-App-Version', '1.9.9')->getJson(self::MOBILE.'/documents/terms')->assertStatus(426);
        $this->withHeader('X-App-Version', '2.0.0')->getJson(self::MOBILE.'/documents/terms')->assertStatus(404);
    }

    public function test_optional_payload_offers_one_version_and_no_minimum(): void
    {
        $this->gate('optional', true);
        $update = $this->getJson(self::MOBILE.'/app-status')->assertOk()->json('data.android.update');
        self::assertSame(['enabled' => true, 'latest_version' => '2.0.0', 'minimum_version' => null, 'mode' => 'optional', 'store_url' => 'https://play.google.com/store/apps/details?id=in.luvzy.app', 'message' => 'Please update'], $update);

        // Only a minimum version saved: it becomes the offered version, still without a block.
        $this->settings(['android_latest_version' => null]);
        $update = $this->getJson(self::MOBILE.'/app-status')->assertOk()->json('data.android.update');
        self::assertSame('1.5.0', $update['latest_version']);
        self::assertNull($update['minimum_version']);
        $this->withHeader('X-App-Version', '1.0.0')->getJson(self::MOBILE.'/documents/terms')->assertStatus(404);

        // The saved values themselves are kept as entered.
        self::assertSame('1.5.0', AppSetting::current()->android_min_version);
    }

    public function test_mandatory_with_only_a_minimum_version_blocks_below_it(): void
    {
        $this->gate('mandatory', true);
        $this->settings(['android_latest_version' => null]);

        $update = $this->getJson(self::MOBILE.'/app-status')->assertOk()->json('data.android.update');
        self::assertNull($update['latest_version']);
        self::assertSame('1.5.0', $update['minimum_version']);
        $this->withHeader('X-App-Version', '1.4.9')->getJson(self::MOBILE.'/documents/terms')->assertStatus(426)->assertJsonPath('update.mode', 'mandatory');
        $this->withHeader('X-App-Version', '1.5.0')->getJson(self::MOBILE.'/documents/terms')->assertStatus(404);
    }

    public function test_an_unknown_saved_mode_is_treated_as_optional(): void
    {
        $this->gate('optional', true);
        $this->settings(['android_update_mode' => 'weird']);

        self::assertSame('optional', $this->getJson(self::MOBILE.'/app-status')->assertOk()->json('data.android.update.mode'));
        $this->withHeader('X-App-Version', '0.1.0')->getJson(self::MOBILE.'/documents/terms')->assertStatus(404);
    }

    public function test_the_toggle_does_not_touch_maintenance(): void
    {
        $this->gate('mandatory', false);
        $this->settings(['android_maintenance_enabled' => true, 'maintenance_title' => 'Back soon']);

        $this->withHeader('X-App-Version', '0.1.0')->getJson(self::MOBILE.'/documents/terms')->assertStatus(503)->assertJsonPath('code', 'app_maintenance');
    }

    public function test_suggestion_is_numeric_and_ignores_junk(): void
    {
        self::assertNull($this->suggestion());

        foreach (['1.9.0', '1.10.0', '1.2.0', 'garbage', '2.0', '3.0.0-beta', '10.0.0.1'] as $version) {
            $this->members($version, 3);
        }

        self::assertSame(['version' => '1.10.0', 'members' => 3], $this->suggestion());
    }

    public function test_suggestion_needs_three_distinct_members(): void
    {
        $this->members('1.0.0', 3);
        $this->members('1.5.0', 2);
        // Many devices of one member are still one member.
        $user = User::factory()->create();
        for ($i = 0; $i < 5; $i++) {
            $this->device('1.6.0', null, $user);
        }

        self::assertSame(['version' => '1.0.0', 'members' => 3], $this->suggestion());
    }

    public function test_a_poisoned_version_from_one_member_is_ignored(): void
    {
        $this->members('1.0.0', 3);
        $this->device('9999.9999.9999');

        self::assertSame('1.0.0', $this->suggestion()['version']);
    }

    public function test_three_colluding_members_cannot_win_in_a_big_fleet(): void
    {
        $this->members('1.0.0', 100);
        $this->members('9999.9999.9999', 3);

        self::assertSame('1.0.0', $this->suggestion()['version']);
    }

    public function test_a_small_fleet_still_suggests_a_version_with_three_members(): void
    {
        $this->members('1.4.0', 40);
        $this->members('1.5.0', 3);

        self::assertSame(['version' => '1.5.0', 'members' => 3], $this->suggestion());
    }

    public function test_devices_not_seen_for_thirty_days_are_ignored(): void
    {
        $this->members('1.0.0', 3);
        $this->members('2.0.0', 3, now()->subDays(31));

        self::assertSame('1.0.0', $this->suggestion()['version']);
    }

    public function test_suggestion_is_null_without_enough_recent_members(): void
    {
        $this->members('1.0.0', 3, now()->subDays(40));
        $this->device('abc');

        self::assertNull($this->suggestion());
    }

    public function test_suggestion_is_cached_for_five_minutes(): void
    {
        $this->members('1.0.0', 3);
        self::assertSame('1.0.0', $this->suggestion()['version']);

        $this->members('2.0.0', 3);
        self::assertSame('1.0.0', app(AppSettingsService::class)->installedVersionSuggestion()['version']);

        $this->travel(301)->seconds();
        self::assertSame('2.0.0', app(AppSettingsService::class)->installedVersionSuggestion()['version']);
    }

    public function test_migration_adds_the_column_with_default_true(): void
    {
        self::assertTrue(Schema::hasColumn('app_settings', 'android_update_enabled'));
        DB::table('app_settings')->where('id', 1)->delete();
        DB::table('app_settings')->insert(['id' => 1, 'created_at' => now()]);

        self::assertTrue((bool) DB::table('app_settings')->where('id', 1)->value('android_update_enabled'));
    }
}
