<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallSession;
use App\Models\PushDevice;
use App\Models\User;
use App\Services\Calls\CalleeReachability;
use App\Services\Realtime\PresencePayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** The ring-capable phone rule (agora.require_ring_device), on. phpunit.xml turns it off for the other suites. */
final class RingDeviceReachabilityTest extends TestCase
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

    private function reach(): CalleeReachability
    {
        return app(CalleeReachability::class);
    }

    /** @param array<string, mixed> $device */
    private function girlWithDevice(array $device = [], bool $withToken = true): User
    {
        $girl = $this->girl(true);
        if ($withToken) {
            $this->addDevice($girl, $device);
        }

        return $girl;
    }

    /** @param array<string, mixed> $device */
    private function addDevice(User $girl, array $device = []): PushDevice
    {
        $token = $girl->createToken('app')->accessToken;
        if (isset($device['token'])) {
            $token->forceFill($device['token'])->save();
            unset($device['token']);
        }

        return PushDevice::query()->create($device + [
            'user_id' => $girl->id, 'personal_access_token_id' => $token->id, 'fid' => 'fid_'.str_pad((string) ++$this->sequence, 22, 'A'),
            'platform' => 'android', 'last_seen_at' => now(),
        ]);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: bool}> */
    public static function deviceMatrix(): array
    {
        return [
            'granted' => [['notifications_permission' => 'granted'], true],
            'unknown permission' => [['notifications_permission' => 'unknown'], true],
            'null permission' => [['notifications_permission' => null], true],
            'denied' => [['notifications_permission' => 'denied'], false],
            'channel blocked' => [['incoming_call_channel' => 'blocked'], false],
            'channel enabled' => [['incoming_call_channel' => 'enabled'], true],
            'channel unknown' => [['incoming_call_channel' => 'unknown'], true],
            'full screen denied still rings' => [['full_screen_intent' => 'denied'], true],
            'seen 29 days ago' => [['last_seen_at' => '-29 days'], true],
            'seen 31 days ago' => [['last_seen_at' => '-31 days'], false],
            'never seen' => [['last_seen_at' => null], false],
            'ios' => [['platform' => 'ios'], false],
            'expired token' => [['token' => ['expires_at' => '-1 minute']], false],
            'token not yet expired' => [['token' => ['expires_at' => '+1 day']], true],
        ];
    }

    /** @param array<string, mixed> $device */
    private function prepare(array $device): array
    {
        if (array_key_exists('last_seen_at', $device) && is_string($device['last_seen_at'])) {
            $device['last_seen_at'] = now()->modify($device['last_seen_at']);
        }
        if (isset($device['token']['expires_at'])) {
            $device['token']['expires_at'] = now()->modify($device['token']['expires_at']);
        }

        return $device;
    }

    #[DataProvider('deviceMatrix')]
    public function test_sql_scope_and_php_predicate_agree_on_every_device_state(array $device, bool $expected): void
    {
        $girl = $this->girlWithDevice($this->prepare($device));

        $this->assertSame($expected, $this->reach()->isReachable($girl));
        $this->assertSame($expected, $this->reach()->hasRingDevice($girl));
        $this->assertSame($expected, $this->reach()->ringReadiness($girl)['ready']);
        $this->assertSame($expected, isset($this->reach()->reachableIds([$girl])[$girl->id]));
        $this->assertSame($expected, $this->reach()->scope(User::query())->whereKey($girl->id)->exists());
        $this->assertTrue($this->reach()->isPresent($girl));
    }

    public function test_a_girl_with_no_device_is_not_reachable_but_is_present(): void
    {
        $girl = $this->girl(true);

        $this->assertFalse($this->reach()->isReachable($girl));
        $this->assertTrue($this->reach()->isPresent($girl));
        $this->assertSame(['ready' => false, 'reason' => 'no_device'], $this->reach()->ringReadiness($girl));
    }

    public function test_a_token_older_than_sanctum_expiration_does_not_count(): void
    {
        config(['sanctum.expiration' => 60]);
        $girl = $this->girlWithDevice(['token' => ['created_at' => now()->subMinutes(61)]]);

        $this->assertFalse($this->reach()->isReachable($girl));
        $this->assertSame('no_device', $this->reach()->ringReadiness($girl)['reason']);

        $fresh = $this->girlWithDevice();
        $this->assertTrue($this->reach()->isReachable($fresh));
    }

    public function test_one_capable_phone_is_enough_and_the_readiness_reasons_are_ordered(): void
    {
        $girl = $this->girl(true);
        $denied = $this->addDevice($girl, ['notifications_permission' => 'denied']);
        $this->assertSame(['ready' => false, 'reason' => 'notifications_denied'], $this->reach()->ringReadiness($girl));
        $this->assertFalse($this->reach()->isReachable($girl));

        $this->addDevice($girl, ['incoming_call_channel' => 'blocked']);
        $this->assertSame(['ready' => false, 'reason' => 'call_alerts_blocked'], $this->reach()->ringReadiness($girl));

        $this->addDevice($girl, ['notifications_permission' => 'granted']);
        $this->assertSame(['ready' => true, 'reason' => null], $this->reach()->ringReadiness($girl));
        $this->assertTrue($this->reach()->isReachable($girl));

        $denied->delete();
        $this->assertTrue($this->reach()->isReachable($girl));
    }

    public function test_an_old_device_gives_no_device_even_when_denied(): void
    {
        $girl = $this->girl(true);
        $this->addDevice($girl, ['notifications_permission' => 'denied', 'last_seen_at' => now()->subDays(40)]);

        $this->assertSame('no_device', $this->reach()->ringReadiness($girl)['reason']);
    }

    public function test_reachable_ids_runs_one_query_for_the_whole_list(): void
    {
        $ready = $this->girlWithDevice();
        $bare = $this->girl(true);
        $denied = $this->girlWithDevice(['notifications_permission' => 'denied']);
        $offline = $this->girl(true, ['presence_status' => 'offline']);
        $this->addDevice($offline);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $ids = array_keys($this->reach()->reachableIds([$ready, $bare, $denied, $offline]));
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame([$ready->id], $ids);
        $this->assertSame(1, $queries);
    }

    public function test_the_rule_off_keeps_the_presence_only_behaviour(): void
    {
        config(['agora.require_ring_device' => false]);
        $girl = $this->girl(true);

        $this->assertTrue($this->reach()->isReachable($girl));
        $this->assertSame(['ready' => true, 'reason' => null], $this->reach()->ringReadiness($girl));
        $this->assertTrue($this->reach()->hasRingDevice($girl));
    }

    public function test_explore_random_calls_and_the_presence_payload_agree(): void
    {
        $boy = $this->boy(500);
        $ready = $this->girlWithDevice();
        $bare = $this->girl(true);

        $flags = collect($this->actingAs($boy)->getJson('/api/v1/home/explore')->assertOk()->json('data'))->pluck('online', 'id');
        $this->assertTrue($flags[$ready->id]);
        $this->assertFalse($flags[$bare->id]);
        $online = collect($this->actingAs($boy)->getJson('/api/v1/home/explore?online_only=1')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$ready->id], array_values(array_intersect($online, [$ready->id, $bare->id])));

        $this->assertTrue(PresencePayload::for($ready)[0]['online']);
        $this->assertFalse(PresencePayload::for($bare->fresh())[0]['online']);

        $callId = $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'idempotency_key' => 'ring-key-000001'])
            ->assertCreated()->json('data.call.id');
        $this->assertSame($ready->id, (int) CallSession::query()->findOrFail($callId)->callee_id);
    }

    public function test_random_call_with_only_a_phoneless_girl_is_unavailable(): void
    {
        $this->girl(true);

        $this->actingAs($this->boy(500))->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'idempotency_key' => 'ring-key-000002'])
            ->assertStatus(409);
    }
}
