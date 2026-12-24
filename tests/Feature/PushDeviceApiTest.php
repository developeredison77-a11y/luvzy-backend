<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\PushDevice;
use App\Models\User;
use App\Services\Auth\MemberSessionTerminator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

final class PushDeviceApiTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private const FID = 'fid_AAAAAAAAAAAAAAAAAAAAAA';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
        $this->actAsAppClient = false; // this file exercises website sessions
    }

    private function bearer(User $user): array
    {
        // The sanctum guard caches the resolved member between requests of one test.
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.$user->createToken('app')->plainTextToken];
    }

    public function test_requires_authentication(): void
    {
        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID, 'platform' => 'android'])->assertUnauthorized();
    }

    public function test_registers_and_upserts_by_fid(): void
    {
        $girl = $this->girl();
        $headers = $this->bearer($girl);

        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID, 'platform' => 'android', 'app_version' => '1.0.0+1'], $headers)
            ->assertOk()->assertJsonPath('data.registered', true);
        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID, 'platform' => 'android', 'app_version' => '1.0.1+2'], $headers)->assertOk();

        $this->assertSame(1, PushDevice::query()->count());
        $device = PushDevice::query()->firstOrFail();
        $this->assertSame($girl->id, $device->user_id);
        $this->assertSame('1.0.1+2', $device->app_version);
        $this->assertNotNull($device->last_seen_at);
    }

    public function test_same_install_signing_in_as_another_member_moves_the_device(): void
    {
        $first = $this->girl();
        $second = $this->girl();

        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID, 'platform' => 'android'], $this->bearer($first))->assertOk();
        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID, 'platform' => 'android'], $this->bearer($second))->assertOk();

        $this->assertSame(1, PushDevice::query()->count());
        $this->assertSame($second->id, PushDevice::query()->firstOrFail()->user_id);
    }

    public function test_website_session_without_a_bearer_token_is_rejected(): void
    {
        $girl = $this->girl();

        $this->actingAs($girl)->postJson('/api/mobile/v1/devices', ['fid' => self::FID, 'platform' => 'android'])
            ->assertStatus(422)->assertJsonValidationErrors('token');
        $this->assertSame(0, PushDevice::query()->count());
    }

    public function test_validates_input(): void
    {
        $headers = $this->bearer($this->girl());

        $this->postJson('/api/mobile/v1/devices', [], $headers)->assertStatus(422)->assertJsonValidationErrors(['fid', 'platform']);
        $this->postJson('/api/mobile/v1/devices', ['fid' => 'bad token with spaces', 'platform' => 'android'], $headers)->assertStatus(422)->assertJsonValidationErrors('fid');
        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID, 'platform' => 'symbian'], $headers)->assertStatus(422)->assertJsonValidationErrors('platform');
    }

    public function test_a_boy_can_register_a_device_too(): void
    {
        $boy = $this->boy();

        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID, 'platform' => 'android', 'notifications_permission' => 'granted'], $this->bearer($boy))
            ->assertOk()->assertJsonPath('data.registered', true);

        $device = PushDevice::query()->firstOrFail();
        $this->assertSame($boy->id, $device->user_id);
        $this->assertSame('granted', $device->notifications_permission);
    }

    public function test_call_alert_fields_are_validated_stored_and_kept_when_an_old_client_omits_them(): void
    {
        $headers = $this->bearer($this->girl());

        // An old client sends neither field.
        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID, 'platform' => 'android'], $headers)->assertOk();
        $device = PushDevice::query()->firstOrFail();
        $this->assertNull($device->incoming_call_channel);
        $this->assertNull($device->full_screen_intent);

        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID, 'platform' => 'android', 'incoming_call_channel' => 'bogus'], $headers)->assertStatus(422)->assertJsonValidationErrors('incoming_call_channel');
        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID, 'platform' => 'android', 'full_screen_intent' => 'maybe'], $headers)->assertStatus(422)->assertJsonValidationErrors('full_screen_intent');

        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID, 'platform' => 'android', 'incoming_call_channel' => 'blocked', 'full_screen_intent' => 'denied'], $headers)->assertOk();
        $device = PushDevice::query()->firstOrFail();
        $this->assertSame('blocked', $device->incoming_call_channel);
        $this->assertSame('denied', $device->full_screen_intent);

        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID, 'platform' => 'android'], $headers)->assertOk();
        $device = PushDevice::query()->firstOrFail();
        $this->assertSame('blocked', $device->incoming_call_channel);
        $this->assertSame('denied', $device->full_screen_intent);

        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID, 'platform' => 'android', 'incoming_call_channel' => 'enabled', 'full_screen_intent' => 'unknown', 'notifications_permission' => 'granted'], $headers)->assertOk();
        $this->assertSame('enabled', PushDevice::query()->firstOrFail()->incoming_call_channel);
    }

    public function test_the_notification_permission_is_optional_validated_and_kept_when_not_sent_again(): void
    {
        $headers = $this->bearer($this->girl());

        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID, 'platform' => 'android'], $headers)->assertOk();
        $this->assertNull(PushDevice::query()->firstOrFail()->notifications_permission);

        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID, 'platform' => 'android', 'notifications_permission' => 'denied'], $headers)->assertOk();
        $this->assertSame('denied', PushDevice::query()->firstOrFail()->notifications_permission);

        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID, 'platform' => 'android'], $headers)->assertOk();
        $this->assertSame('denied', PushDevice::query()->firstOrFail()->notifications_permission);

        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID, 'platform' => 'android', 'notifications_permission' => 'unknown'], $headers)->assertOk();
        $this->assertSame('unknown', PushDevice::query()->firstOrFail()->notifications_permission);

        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID, 'platform' => 'android', 'notifications_permission' => 'maybe'], $headers)
            ->assertStatus(422)->assertJsonValidationErrors('notifications_permission');
    }

    public function test_the_registration_id_is_never_returned(): void
    {
        $girl = $this->girl();
        $response = $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID, 'platform' => 'android'], $this->bearer($girl))->assertOk();

        $this->assertStringNotContainsString(self::FID, $response->getContent());
        $this->assertArrayNotHasKey('fid', PushDevice::query()->firstOrFail()->toArray());
    }

    public function test_logout_removes_the_device_with_its_token(): void
    {
        $girl = $this->girl();
        $headers = $this->bearer($girl);
        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID, 'platform' => 'android'], $headers)->assertOk();

        $this->postJson('/api/mobile/v1/auth/logout', [], $headers)->assertSuccessful();

        $this->assertSame(0, PushDevice::query()->count());
    }

    public function test_forced_logout_removes_every_device_of_the_member(): void
    {
        $girl = $this->girl();
        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID, 'platform' => 'android'], $this->bearer($girl))->assertOk();
        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID.'2', 'platform' => 'android'], $this->bearer($girl))->assertOk();
        $other = $this->girl();
        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID.'3', 'platform' => 'android'], $this->bearer($other))->assertOk();

        app(MemberSessionTerminator::class)->revoke($girl);

        $this->assertSame([$other->id], PushDevice::query()->pluck('user_id')->all());
    }

    public function test_account_deletion_removes_the_devices(): void
    {
        $girl = $this->girl();
        $headers = $this->bearer($girl);
        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID, 'platform' => 'android'], $headers)->assertOk();

        $this->postJson('/api/mobile/v1/account/deletion', ['confirmation' => 'DELETE'], $headers)->assertOk();

        $this->assertSame(0, PushDevice::query()->count());
    }

    public function test_accepts_a_classic_fcm_registration_token_too(): void
    {
        $token = str_repeat('a', 11).':APA91b'.str_repeat('x', 120);

        $this->postJson('/api/mobile/v1/devices', ['fid' => $token, 'platform' => 'android'], $this->bearer($this->girl()))->assertOk();

        $this->assertSame($token, PushDevice::query()->firstOrFail()->fid);
    }

    public function test_a_token_re_registering_with_a_new_id_replaces_its_row(): void
    {
        $headers = $this->bearer($this->girl());

        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID, 'platform' => 'android'], $headers)->assertOk();
        $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID.'NEW', 'platform' => 'android'], $headers)->assertOk();

        $this->assertSame([self::FID.'NEW'], PushDevice::query()->pluck('fid')->all());
    }

    public function test_a_member_keeps_only_the_five_most_recent_devices(): void
    {
        $girl = $this->girl();
        for ($i = 1; $i <= 7; $i++) {
            $this->travel(1)->seconds();
            $this->postJson('/api/mobile/v1/devices', ['fid' => self::FID.$i, 'platform' => 'android'], $this->bearer($girl))->assertOk();
        }

        $this->assertEqualsCanonicalizing(
            [self::FID.'3', self::FID.'4', self::FID.'5', self::FID.'6', self::FID.'7'],
            PushDevice::query()->pluck('fid')->all(),
        );
    }
}
