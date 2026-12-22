<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPresenceChanged;
use App\Models\AdminUser;
use App\Models\CallSession;
use App\Models\PushDevice;
use App\Models\User;
use App\Services\Admin\UserPresenceService;
use App\Services\Calls\RingDevicePresence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** Going online, device changes and the sweep with agora.require_ring_device on (phpunit.xml leaves it off). */
final class RingDevicePresenceTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
        config(['agora.require_ring_device' => true, 'agora.ring_device_fresh_days' => 30]);
    }

    /** @param array<string, mixed> $device */
    private function addDevice(User $girl, array $device = []): PushDevice
    {
        $token = $girl->createToken('app')->accessToken;

        return PushDevice::query()->create($device + [
            'user_id' => $girl->id, 'personal_access_token_id' => $token->id, 'fid' => 'fid_'.str_pad((string) ++$this->sequence, 22, 'A'),
            'platform' => 'android', 'last_seen_at' => now(),
        ]);
    }

    private function bearer(User $user): array
    {
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.$user->createToken('app')->plainTextToken];
    }

    private function offlineGirl(): User
    {
        return $this->girl(true, ['presence_status' => 'offline']);
    }

    public function test_a_girl_without_a_phone_cannot_go_online_on_the_website_or_the_app(): void
    {
        $girl = $this->offlineGirl();

        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => true])
            ->assertStatus(409)
            ->assertJsonPath('code', 'ring_device_required')
            ->assertJsonPath('reason', 'no_device')
            ->assertJsonPath('message', __('errors.presence.ring_device_required.no_device'));
        $this->patchJson('/api/mobile/v1/home/presence', ['online' => true], $this->bearer($girl))
            ->assertStatus(409)->assertJsonPath('code', 'ring_device_required')->assertJsonPath('reason', 'no_device');

        $this->assertSame('offline', $girl->fresh()->presence_status);
        $this->assertSame(0, DB::table('member_presence_changes')->where('user_id', $girl->id)->count());
    }

    public function test_the_409_reason_follows_her_phone_state(): void
    {
        $girl = $this->offlineGirl();
        $device = $this->addDevice($girl, ['notifications_permission' => 'denied']);

        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => true])->assertStatus(409)->assertJsonPath('reason', 'notifications_denied');

        $device->forceFill(['notifications_permission' => 'granted', 'incoming_call_channel' => 'blocked'])->save();
        $this->patchJson('/api/v1/home/presence', ['online' => true])->assertStatus(409)->assertJsonPath('reason', 'call_alerts_blocked');
    }

    public function test_a_girl_with_a_ready_phone_goes_online_and_always_can_go_offline(): void
    {
        $girl = $this->offlineGirl();
        $this->addDevice($girl, ['notifications_permission' => 'granted']);

        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => true])->assertOk()->assertJsonPath('online', true);
        $this->assertSame('online', $girl->fresh()->presence_status);

        PushDevice::query()->delete();
        $this->patchJson('/api/v1/home/presence', ['online' => false])->assertOk()->assertJsonPath('online', false);
        $this->assertSame('offline', $girl->fresh()->presence_status);
    }

    public function test_boys_are_unaffected(): void
    {
        $boy = $this->boy();

        $this->actingAs($boy)->patchJson('/api/v1/home/presence', ['online' => true])->assertOk();
    }

    public function test_flag_off_changes_nothing(): void
    {
        config(['agora.require_ring_device' => false]);
        $girl = $this->offlineGirl();

        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => true])->assertOk();
        $this->assertSame('online', $girl->fresh()->presence_status);
        $this->assertSame(['ready' => true, 'reason' => null], $this->actingAs($girl)->getJson('/api/v1/home')->json('profile.call_readiness'));

        $this->assertFalse(app(RingDevicePresence::class)->reconcile($girl->fresh()));
        $this->assertSame(0, app(RingDevicePresence::class)->sweep());
        $this->assertSame('online', $girl->fresh()->presence_status);
    }

    public function test_home_reports_call_readiness_for_a_girl_and_null_for_a_boy(): void
    {
        $girl = $this->offlineGirl();
        $boy = $this->boy();

        $this->actingAs($girl)->getJson('/api/v1/home')->assertOk()
            ->assertJsonPath('profile.call_readiness', ['ready' => false, 'reason' => 'no_device']);

        $this->addDevice($girl);
        $this->getJson('/api/v1/home')->assertJsonPath('profile.call_readiness', ['ready' => true, 'reason' => null]);

        $this->actingAs($boy)->getJson('/api/v1/home')->assertOk()->assertJsonPath('profile.call_readiness', null);
    }

    public function test_a_device_post_that_removes_her_last_ring_capable_phone_sets_her_offline_and_ends_ringing_calls(): void
    {
        $girl = $this->girl();
        $this->addDevice($girl, ['fid' => 'fid_AAAAAAAAAAAAAAAAAAAAAA']);
        $boy = $this->boy(500);
        $call = (int) $this->startVideoCall($boy, $girl, 'ring-dev-key-0001', 'video')['call']['id'];
        $headers = $this->bearer($girl);

        $this->postJson('/api/mobile/v1/devices', [
            'fid' => 'fid_AAAAAAAAAAAAAAAAAAAAAA', 'platform' => 'android', 'notifications_permission' => 'denied',
        ], $headers)->assertOk();

        $this->assertSame('offline', $girl->fresh()->presence_status);
        $this->assertSame(MemberPresenceChanged::SOURCE_NO_RING_DEVICE, DB::table('member_presence_changes')->where('user_id', $girl->id)->latest('id')->value('source'));
        $this->assertNotSame('ringing', CallSession::query()->find($call)->status);
    }

    public function test_a_device_post_with_a_ready_phone_keeps_her_online(): void
    {
        $girl = $this->girl();
        $this->addDevice($girl);

        $this->postJson('/api/mobile/v1/devices', [
            'fid' => 'fid_BBBBBBBBBBBBBBBBBBBBBB', 'platform' => 'android', 'notifications_permission' => 'granted', 'incoming_call_channel' => 'enabled', 'full_screen_intent' => 'denied',
        ], $this->bearer($girl))->assertOk();

        $this->assertSame('online', $girl->fresh()->presence_status);
    }

    public function test_an_install_moving_to_another_member_takes_the_ring_device_from_the_first(): void
    {
        $first = $this->girl();
        $this->addDevice($first, ['fid' => 'fid_AAAAAAAAAAAAAAAAAAAAAA']);
        $second = $this->offlineGirl();

        $this->postJson('/api/mobile/v1/devices', ['fid' => 'fid_AAAAAAAAAAAAAAAAAAAAAA', 'platform' => 'android'], $this->bearer($second))->assertOk();

        $this->assertSame('offline', $first->fresh()->presence_status);
    }

    public function test_signing_out_of_her_last_ringing_phone_sets_her_offline_even_with_the_website_open(): void
    {
        $girl = $this->girl();
        $phone = $this->addDevice($girl);
        // The website stays signed in (another live token), so the session-end rule alone keeps her online.
        $girl->createToken('website');
        $token = $girl->tokens()->whereKey($phone->personal_access_token_id)->firstOrFail();

        $this->actingAs($girl, 'sanctum');
        $girl->withAccessToken($token);
        $this->postJson('/api/mobile/v1/auth/logout')->assertOk();

        $this->assertDatabaseMissing('push_devices', ['id' => $phone->id]);
        $this->assertSame('offline', $girl->fresh()->presence_status);
        $this->assertSame(MemberPresenceChanged::SOURCE_NO_RING_DEVICE, DB::table('member_presence_changes')->where('user_id', $girl->id)->latest('id')->value('source'));
    }

    public function test_signing_out_of_one_phone_keeps_her_online_while_another_phone_can_ring(): void
    {
        $girl = $this->girl();
        $first = $this->addDevice($girl);
        $this->addDevice($girl);
        $token = $girl->tokens()->whereKey($first->personal_access_token_id)->firstOrFail();

        $this->actingAs($girl, 'sanctum');
        $girl->withAccessToken($token);
        $this->postJson('/api/mobile/v1/auth/logout')->assertOk();

        $this->assertSame('online', $girl->fresh()->presence_status);
    }

    public function test_reconcile_leaves_ready_offline_and_boy_members_alone(): void
    {
        $ready = $this->girl();
        $this->addDevice($ready);
        $offline = $this->offlineGirl();
        $boy = $this->boy();
        $service = app(RingDevicePresence::class);

        $this->assertFalse($service->reconcile($ready));
        $this->assertFalse($service->reconcile($offline));
        $this->assertFalse($service->reconcile($boy));
        $this->assertTrue($service->reconcile($this->girl()));
    }

    // The older session sweep (same command) already takes girls with no live token, so only the stale phone is left there.
    public function test_the_command_sets_a_girl_with_a_stale_phone_offline_and_keeps_ready_girls(): void
    {
        $ready = $this->girl();
        $this->addDevice($ready);
        $stale = $this->girl();
        $this->addDevice($stale, ['last_seen_at' => now()->subDays(31)]);

        $this->artisan('presence:sweep-ended-sessions')->expectsOutputToContain('Set 1 girls offline (no phone that can ring)')->assertSuccessful();

        $this->assertSame('online', $ready->fresh()->presence_status);
        $this->assertSame('offline', $stale->fresh()->presence_status);
        $this->assertSame(MemberPresenceChanged::SOURCE_NO_RING_DEVICE, DB::table('member_presence_changes')->where('user_id', $stale->id)->latest('id')->value('source'));
    }

    public function test_the_sweep_also_catches_an_expired_token_and_a_girl_with_no_phone(): void
    {
        $tokenGone = $this->girl();
        $this->addDevice($tokenGone)->token->forceFill(['expires_at' => now()->subMinute()])->save();
        $none = $this->girl();
        $ready = $this->girl();
        $this->addDevice($ready);

        $this->assertSame(2, app(RingDevicePresence::class)->sweep());

        $this->assertSame('online', $ready->fresh()->presence_status);
        $this->assertSame('offline', $tokenGone->fresh()->presence_status);
        $this->assertSame('offline', $none->fresh()->presence_status);
    }

    public function test_the_sweep_query_count_does_not_grow_with_the_number_of_ready_girls(): void
    {
        $count = function (): int {
            $queries = 0;
            DB::listen(static function () use (&$queries): void {
                $queries++;
            });
            app(RingDevicePresence::class)->sweep();

            return $queries;
        };
        for ($i = 0; $i < 2; $i++) {
            $this->addDevice($this->girl());
        }
        $small = $count();
        for ($i = 0; $i < 8; $i++) {
            $this->addDevice($this->girl());
        }
        $large = $count();

        $this->assertSame($small, $large);
        $this->assertLessThanOrEqual(6, $large);
    }

    public function test_an_admin_cannot_set_a_girl_without_a_phone_online_but_can_with_one(): void
    {
        $girl = $this->offlineGirl();
        $admin = AdminUser::query()->create(['name' => 'Support', 'email' => 'support@ring.example.test', 'password' => Hash::make('correct-horse-battery-staple')]);
        $request = Request::create('/admin/users/'.$girl->id.'/presence', 'PATCH');

        try {
            app(UserPresenceService::class)->update($request, $admin, $girl, 'online', 'Support request');
            $this->fail('Expected the admin presence change to be refused.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('no phone that can ring', $exception->errors()['presence'][0]);
        }
        $this->assertSame('offline', $girl->fresh()->presence_status);

        $this->addDevice($girl);
        app(UserPresenceService::class)->update($request, $admin, $girl->fresh(), 'online', 'Support request');
        $this->assertSame('online', $girl->fresh()->presence_status);
    }
}
