<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendCallPush;
use App\Models\CallSession;
use App\Models\PushDevice;
use App\Models\User;
use App\Services\Calls\CallPushMessages;
use App\Services\Calls\CallService;
use App\Services\Push\FcmAccessTokenProvider;
use App\Services\Push\FcmClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

final class CallPushTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private const FCM = 'https://fcm.googleapis.com/v1/projects/proj-1/messages:send';

    private const FID = 'fid_AAAAAAAAAAAAAAAAAAAAAA';

    private User $boy;

    private User $girl;

    /** @var callable(): mixed what the fake FCM answers next; tests replace it */
    private $responder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->responder = static fn () => Http::response(['name' => 'ok'], 200);
        $this->bootCallFixtures();
        config(['services.fcm.enabled' => true, 'services.fcm.project_id' => 'proj-1']);
        $this->app->instance(FcmAccessTokenProvider::class, new class implements FcmAccessTokenProvider
        {
            public function token(): string
            {
                return 'bearer-abc';
            }

            public function forget(): void {}
        });
        $this->app->forgetInstance(FcmClient::class);
        Http::fake([self::FCM => fn () => ($this->responder)()]);

        $this->boy = $this->boy(500);
        $this->girl = $this->girl();
        $this->device($this->girl, self::FID);
    }

    private function device(User $user, string $fid): PushDevice
    {
        $token = $user->createToken('app')->accessToken;

        return PushDevice::query()->create([
            'user_id' => $user->id, 'personal_access_token_id' => $token->id, 'fid' => $fid, 'platform' => 'android', 'last_seen_at' => now(),
        ]);
    }

    /** @return list<array<string,mixed>> the `message` objects sent so far */
    private function sent(): array
    {
        return Http::recorded(fn (Request $request): bool => $request->url() === self::FCM)
            ->map(fn (array $pair): array => $pair[0]->data()['message'])->values()->all();
    }

    private function ring(string $key = 'call-key-000001', string $type = 'video'): int
    {
        return (int) $this->startVideoCall($this->boy, $this->girl, $key, $type)['call']['id'];
    }

    private function runJob(int $id, string $kind): void
    {
        (new SendCallPush($id, $kind))->handle(app(FcmClient::class), app(CallPushMessages::class));
    }

    public function test_an_incoming_push_goes_to_the_callee_device_when_the_call_is_created(): void
    {
        $id = $this->ring(type: 'audio');

        $messages = $this->sent();
        $this->assertCount(1, $messages);
        $message = $messages[0];
        $this->assertSame(self::FID, $message['fid']);
        $this->assertSame(['type', 'call_id', 'call_type', 'caller_name', 'ring_seconds', 'ring_expires_at_ms', 'decline_url'], array_keys($message['data']));
        $this->assertSame('call.incoming', $message['data']['type']);
        $this->assertSame((string) $id, $message['data']['call_id']);
        $this->assertSame('audio', $message['data']['call_type']);
        $this->assertSame($this->boy->name, $message['data']['caller_name']);
        $this->assertSame('45', $message['data']['ring_seconds']);
        $this->assertSame((string) CallSession::query()->findOrFail($id)->ring_expires_at->getTimestampMs(), $message['data']['ring_expires_at_ms']);
        $this->assertStringStartsWith('http://localhost/api/mobile/v1/push/calls/'.$id.'/decline/'.$this->girl->id.'?', $message['data']['decline_url']);
        foreach ($message['data'] as $value) {
            $this->assertIsString($value);
        }
        $this->assertSame(['priority' => 'HIGH', 'ttl' => '45s'], $message['android']);
        $this->assertArrayNotHasKey('notification', $message);
    }

    public function test_a_callee_without_devices_gets_nothing(): void
    {
        PushDevice::query()->delete();
        $this->ring();

        $this->assertSame([], $this->sent());
    }

    public function test_every_way_a_ring_stops_sends_a_cancel_with_a_collapse_key(): void
    {
        $actions = [
            'accept' => [fn (int $id) => $this->actingAs($this->girl)->postJson("/api/v1/calls/{$id}/accept"), 'ongoing'],
            'reject' => [fn (int $id) => $this->actingAs($this->girl)->postJson("/api/v1/calls/{$id}/reject"), 'rejected'],
            'cancel' => [fn (int $id) => $this->actingAs($this->boy)->postJson("/api/v1/calls/{$id}/cancel"), 'cancelled'],
            'caller end while ringing' => [fn (int $id) => $this->actingAs($this->boy)->postJson("/api/v1/calls/{$id}/end"), 'cancelled'],
        ];

        $n = 0;
        foreach ($actions as $label => [$act, $status]) {
            $id = $this->ring('call-key-00001'.++$n);
            $act($id)->assertOk();

            $messages = array_values(array_filter($this->sent(), fn (array $m): bool => $m['data']['call_id'] === (string) $id));
            $this->assertCount(2, $messages, $label);
            $this->assertSame(['type' => 'call.cancel', 'call_id' => (string) $id, 'status' => $status], $messages[1]['data'], $label);
            $this->assertSame(['priority' => 'HIGH', 'ttl' => '60s', 'collapse_key' => 'call-'.$id], $messages[1]['android'], $label);
            if ($status === 'ongoing') {
                $this->actingAs($this->girl)->postJson("/api/v1/calls/{$id}/end")->assertOk();
            }
        }
    }

    public function test_a_missed_call_sends_a_cancel(): void
    {
        $id = $this->ring();
        $this->travel(46)->seconds();

        app(CallService::class)->sweep();

        $this->assertSame('missed', CallSession::query()->findOrFail($id)->status);
        $messages = $this->sent();
        // incoming, cancel and the generic Missed Call notification push
        $this->assertCount(3, $messages);
        $this->assertSame(['type' => 'call.cancel', 'call_id' => (string) $id, 'status' => 'missed'], $messages[1]['data']);
        $this->assertSame('notif', $messages[2]['data']['kind']);
    }

    public function test_ending_an_answered_call_sends_no_further_push(): void
    {
        $call = $this->answeredCall($this->boy, $this->girl);
        $before = count($this->sent());

        $this->actingAs($this->girl)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();

        $this->assertSame($before, count($this->sent()));
    }

    public function test_nothing_is_dispatched_or_sent_while_fcm_is_disabled(): void
    {
        config(['services.fcm.enabled' => false]);
        Queue::fake();

        $id = $this->ring();
        $this->actingAs($this->girl)->postJson("/api/v1/calls/{$id}/reject")->assertOk();

        Queue::assertNotPushed(SendCallPush::class);
        Http::assertNothingSent();
    }

    public function test_pushes_use_the_push_queue_after_commit(): void
    {
        Queue::fake();

        $this->ring();

        Queue::assertPushedOn('push', SendCallPush::class, fn (SendCallPush $job): bool => $job->kind === 'incoming' && $job->afterCommit === true);
    }

    public function test_an_unregistered_device_is_deleted_and_a_healthy_one_still_gets_the_push(): void
    {
        $this->device($this->girl, self::FID.'good');
        $answers = [
            Http::response(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404),
            Http::response(['name' => 'ok'], 200),
        ];
        $this->responder = static function () use (&$answers) {
            return array_shift($answers);
        };

        $this->ring();

        $this->assertCount(1, PushDevice::query()->get());
    }

    public function test_an_unregistered_last_device_sets_the_girl_offline_while_the_ring_rule_is_on(): void
    {
        config(['agora.require_ring_device' => true]);
        $this->responder = static fn () => Http::response(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404);

        $this->ring();

        $this->assertCount(0, PushDevice::query()->get());
        $this->assertSame('offline', $this->girl->fresh()->presence_status);
        $this->assertSame('no_ring_device', DB::table('member_presence_changes')->where('user_id', $this->girl->id)->latest('id')->value('source'));
    }

    public function test_an_unregistered_device_leaves_her_online_while_the_ring_rule_is_off(): void
    {
        config(['agora.require_ring_device' => false]);
        $this->responder = static fn () => Http::response(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404);

        $this->ring();

        $this->assertSame('online', $this->girl->fresh()->presence_status);
    }

    public function test_an_incoming_push_is_skipped_once_the_call_is_no_longer_ringing_or_has_expired(): void
    {
        $id = $this->ring();
        $this->actingAs($this->girl)->postJson("/api/v1/calls/{$id}/accept")->assertOk();
        $sent = count($this->sent()); // incoming + cancel

        $this->runJob($id, SendCallPush::KIND_INCOMING);
        $this->assertSame($sent, count($this->sent()));

        $this->actingAs($this->girl)->postJson("/api/v1/calls/{$id}/end")->assertOk();
        $second = $this->ring('call-key-000002');
        $sent = count($this->sent());
        $this->travel(46)->seconds();
        $this->runJob($second, SendCallPush::KIND_INCOMING);
        $this->assertSame($sent, count($this->sent()));
    }

    public function test_a_retryable_failure_retries_only_the_failed_device(): void
    {
        $second = $this->device($this->girl, self::FID.'B');
        $answers = [Http::response(['name' => 'ok'], 200), Http::response(['error' => ['status' => 'UNAVAILABLE']], 503), Http::response(['name' => 'ok'], 200)];
        $this->responder = static function () use (&$answers) {
            return array_shift($answers);
        };

        $this->ring();

        $fids = array_column($this->sent(), 'fid');
        $this->assertSame([self::FID, self::FID.'B', self::FID.'B'], $fids);
    }

    public function test_the_retry_is_queued_with_only_the_failed_device_ids_and_gives_up_after_three_rounds(): void
    {
        $second = $this->device($this->girl, self::FID.'B');
        $id = $this->ring();
        Queue::fake();
        $answers = [Http::response(['name' => 'ok'], 200), Http::response(['error' => ['status' => 'UNAVAILABLE']], 503)];
        $this->responder = static function () use (&$answers) {
            return array_shift($answers);
        };

        $this->runJob($id, SendCallPush::KIND_INCOMING);

        Queue::assertPushed(SendCallPush::class, fn (SendCallPush $job): bool => $job->deviceIds === [$second->id] && $job->round === 2);

        Queue::fake();
        $this->responder = static fn () => Http::response(['error' => ['status' => 'UNAVAILABLE']], 503);
        (new SendCallPush($id, SendCallPush::KIND_INCOMING, [$second->id], SendCallPush::MAX_ROUNDS))->handle(app(FcmClient::class), app(CallPushMessages::class));
        Queue::assertNotPushed(SendCallPush::class);
    }

    public function test_devices_with_an_expired_token_are_skipped(): void
    {
        PushDevice::query()->delete();
        $expired = $this->device($this->girl, self::FID.'E');
        $expired->token->forceFill(['expires_at' => now()->subMinute()])->save();
        $old = $this->device($this->girl, self::FID.'O');
        $old->token->forceFill(['created_at' => now()->subMinutes((int) config('sanctum.expiration') + 1)])->save();
        $this->device($this->girl, self::FID.'G');

        $this->ring();

        $this->assertSame([self::FID.'G'], array_column($this->sent(), 'fid'));
    }

    public function test_unsigned_requests_get_403_without_consuming_the_throttle_or_revealing_whether_the_call_exists(): void
    {
        $id = $this->ring();
        $url = $this->sent()[0]['data']['decline_url'];
        $unsigned = "http://localhost/api/mobile/v1/push/calls/{$id}/decline/{$this->girl->id}";
        $missing = 'http://localhost/api/mobile/v1/push/calls/99999/decline/'.$this->girl->id;

        for ($i = 0; $i < 15; $i++) {
            $this->postJson($unsigned.'?signature=bad')->assertForbidden();
            $this->postJson($missing)->assertForbidden();
        }

        $this->postJson($url)->assertOk();
    }

    public function test_the_signed_decline_url_rejects_the_call_without_a_bearer_token_and_is_idempotent(): void
    {
        $id = $this->ring();
        $url = $this->sent()[0]['data']['decline_url'];
        $this->app['auth']->forgetGuards();

        $this->postJson($url)->assertOk()->assertJsonPath('data.status', 'rejected');
        $call = CallSession::query()->findOrFail($id);
        $this->assertSame('rejected', $call->status);
        $this->assertSame($this->girl->id, $call->ended_by_user_id);

        $this->postJson($url)->assertOk()->assertJsonPath('data.status', 'rejected'); // Replay.
    }

    public function test_the_decline_url_refuses_a_call_that_is_no_longer_ringing(): void
    {
        $id = $this->ring();
        $url = $this->sent()[0]['data']['decline_url'];
        $this->actingAs($this->girl)->postJson("/api/v1/calls/{$id}/accept")->assertOk();
        $this->app['auth']->forgetGuards();

        $this->postJson($url)->assertStatus(409);
        $this->assertSame('ongoing', CallSession::query()->findOrFail($id)->status);
    }

    public function test_a_tampered_or_expired_decline_url_is_forbidden(): void
    {
        $id = $this->ring();
        $url = $this->sent()[0]['data']['decline_url'];

        $this->postJson(str_replace('/decline/'.$this->girl->id, '/decline/'.$this->boy->id, $url))->assertForbidden();
        $this->postJson((string) preg_replace('/signature=[0-9a-f]{4}/', 'signature=0000', $url))->assertForbidden();
        $other = (int) $this->startVideoCall($this->boy(500), $this->girl(), 'call-key-000009')['call']['id'];
        $this->postJson((string) preg_replace('#/push/calls/\d+/#', '/push/calls/'.$other.'/', $url))->assertForbidden();
        $this->postJson(strtok($url, '?'))->assertForbidden();
        $this->assertSame('ringing', CallSession::query()->findOrFail($id)->status);

        $this->travel(46)->seconds();
        $this->postJson($url)->assertForbidden();
    }

    public function test_the_decline_url_signature_ignores_the_host_it_is_called_on(): void
    {
        $id = $this->ring();
        $url = $this->sent()[0]['data']['decline_url'];

        $this->postJson(str_replace('http://localhost', 'http://127.0.0.1:8030', $url))->assertOk();
        $this->assertSame('rejected', CallSession::query()->findOrFail($id)->status);
    }

    public function test_the_decline_url_base_comes_from_the_public_base_url_when_set(): void
    {
        config(['services.fcm.public_base_url' => 'http://127.0.0.1:8030/']);
        $id = $this->ring();

        $url = $this->sent()[0]['data']['decline_url'];
        $this->assertStringStartsWith('http://127.0.0.1:8030/api/mobile/v1/push/calls/'.$id.'/decline/', $url);
        $this->postJson($url)->assertOk();
    }

    public function test_the_target_field_follows_the_registration_id_format_and_both_are_cleaned_up(): void
    {
        PushDevice::query()->delete();
        $token = str_repeat('a', 11).':APA91b'.str_repeat('x', 120);
        $this->device($this->girl, 'cAAAAAAAAAAAAAAAAAAAAA');
        $this->device($this->girl, $token);
        $this->assertSame(['fid', 'token'], [SendCallPush::targetField('cAAAAAAAAAAAAAAAAAAAAA'), SendCallPush::targetField($token)]);
        $this->assertSame('token', SendCallPush::targetField(str_repeat('a', 65)));

        $this->ring();

        $messages = $this->sent();
        $this->assertCount(2, $messages);
        $this->assertSame('cAAAAAAAAAAAAAAAAAAAAA', $messages[0]['fid']);
        $this->assertArrayNotHasKey('token', $messages[0]);
        $this->assertSame($token, $messages[1]['token']);
        $this->assertArrayNotHasKey('fid', $messages[1]);

        $this->responder = static fn () => Http::response(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404);
        $this->actingAs($this->girl)->postJson('/api/v1/calls/'.CallSession::query()->latest('id')->value('id').'/reject')->assertOk();
        $this->assertSame(0, PushDevice::query()->count());
    }
}
