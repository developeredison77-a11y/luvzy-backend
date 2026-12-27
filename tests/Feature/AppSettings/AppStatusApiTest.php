<?php

declare(strict_types=1);

namespace Tests\Feature\AppSettings;

use App\Models\AppSetting;
use App\Services\AppSettings\AppSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AppStatusApiTest extends TestCase
{
    use RefreshDatabase;

    private const DEFAULTS = [
        'data' => [
            'android' => [
                'maintenance' => ['enabled' => false, 'title' => null, 'description' => null, 'restore_message' => null],
                'migration' => ['enabled' => false, 'app_name' => null, 'package_id' => null, 'store_url' => null, 'title' => null, 'description' => null],
                'update' => ['enabled' => true, 'latest_version' => null, 'minimum_version' => null, 'mode' => 'optional', 'store_url' => null, 'message' => null],
            ],
            'website' => [
                'maintenance' => ['enabled' => false, 'title' => null, 'description' => null, 'restore_message' => null],
                'play_banner' => ['enabled' => false, 'text' => null, 'button_text' => null, 'store_url' => null],
            ],
            'updated_at' => null,
        ],
    ];

    public function test_both_surfaces_return_the_exact_default_shape_without_auth(): void
    {
        foreach (['/api/v1/app-status', '/api/mobile/v1/app-status'] as $path) {
            $response = $this->getJson($path)->assertOk();
            self::assertSame(self::DEFAULTS, $response->json(), $path);
            self::assertStringContainsString('public', (string) $response->headers->get('Cache-Control'), $path);
            self::assertStringContainsString('max-age=15', (string) $response->headers->get('Cache-Control'), $path);
        }
    }

    public function test_saved_values_are_returned_in_their_places_and_nothing_else(): void
    {
        AppSetting::current()->forceFill([
            'android_latest_version' => '1.4.0', 'android_min_version' => '1.2.0', 'android_update_mode' => 'mandatory',
            'android_update_url' => 'https://play.google.com/store/apps/details?id=in.luvzy.app', 'android_update_message' => 'Update now',
            'migration_enabled' => true, 'migration_app_name' => 'Luvzy 2', 'migration_package_id' => 'in.luvzy.two',
            'migration_store_url' => 'https://play.google.com/store/apps/details?id=in.luvzy.two', 'migration_title' => 'We moved', 'migration_description' => 'Install the new app',
            'android_maintenance_enabled' => true, 'website_maintenance_enabled' => false,
            'maintenance_title' => 'Back soon', 'maintenance_description' => 'Upgrading', 'maintenance_restore_message' => 'Around 5pm',
            'website_banner_enabled' => true, 'website_banner_text' => 'Get the app', 'website_banner_url' => 'https://play.google.com/store/apps/details?id=in.luvzy.app', 'website_banner_button_text' => 'Install',
            'updated_by_admin_id' => null, 'updated_at' => '2026-12-24 10:00:00',
        ])->save();
        app(AppSettingsService::class)->forget();

        $data = $this->getJson('/api/mobile/v1/app-status')->assertOk()->json('data');

        self::assertSame(['android', 'website', 'updated_at'], array_keys($data));
        self::assertSame(['maintenance', 'migration', 'update'], array_keys($data['android']));
        self::assertSame(['maintenance', 'play_banner'], array_keys($data['website']));
        self::assertTrue($data['android']['maintenance']['enabled']);
        self::assertFalse($data['website']['maintenance']['enabled']);
        self::assertSame('Back soon', $data['website']['maintenance']['title']);
        self::assertSame(['enabled' => true, 'latest_version' => '1.4.0', 'minimum_version' => '1.2.0', 'mode' => 'mandatory', 'store_url' => 'https://play.google.com/store/apps/details?id=in.luvzy.app', 'message' => 'Update now'], $data['android']['update']);
        self::assertSame('in.luvzy.two', $data['android']['migration']['package_id']);
        self::assertSame(['enabled' => true, 'text' => 'Get the app', 'button_text' => 'Install', 'store_url' => 'https://play.google.com/store/apps/details?id=in.luvzy.app'], $data['website']['play_banner']);
        self::assertStringStartsWith('2026-12-24T10:00:00', (string) $data['updated_at']);
        self::assertStringNotContainsString('updated_by', (string) json_encode($data));
    }

    public function test_the_public_cached_response_is_stateless_even_from_a_stateful_frontend_origin(): void
    {
        config(['session.driver' => 'database']);
        $this->app['session']->forgetDrivers();
        $before = DB::table('sessions')->count();

        foreach (['/api/v1/app-status', '/api/mobile/v1/app-status'] as $path) {
            $response = $this->withHeaders(['Origin' => 'http://localhost:3000', 'Referer' => 'http://localhost:3000/'])->getJson($path)->assertOk();
            self::assertSame([], $response->headers->getCookies(), $path);
            self::assertFalse($response->headers->has('Set-Cookie'), $path);
        }

        self::assertSame($before, DB::table('sessions')->count());
    }

    public function test_the_endpoint_is_rate_limited_to_six_hundred_a_minute(): void
    {
        for ($i = 0; $i < 600; $i++) {
            $this->getJson('/api/v1/app-status')->assertOk();
        }

        $this->getJson('/api/v1/app-status')->assertTooManyRequests();
    }

    public function test_the_cached_payload_expires_after_sixty_seconds_without_an_explicit_forget(): void
    {
        $service = app(AppSettingsService::class);
        $service->forget();
        self::assertFalse($service->payload()['android']['maintenance']['enabled']);

        // Written behind the service's back (no forget), as another process would.
        AppSetting::current()->forceFill(['android_maintenance_enabled' => true])->saveQuietly();

        // The in-process memo is scoped per request; start a new one, as the next request would.
        $this->app->forgetScopedInstances();
        $this->travel(59)->seconds();
        self::assertFalse(app(AppSettingsService::class)->payload()['android']['maintenance']['enabled']);

        $this->app->forgetScopedInstances();
        $this->travel(61)->seconds();
        self::assertTrue(app(AppSettingsService::class)->payload()['android']['maintenance']['enabled']);
    }
}
