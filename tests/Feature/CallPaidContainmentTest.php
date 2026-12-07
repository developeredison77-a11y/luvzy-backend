<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallSession;
use App\Services\Calls\AgoraTokenService;
use App\Services\Calls\CallException;
use App\Services\Calls\CallService;
use App\Support\Agora\AccessToken2;
use App\Support\Agora\ServiceRtc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

final class CallPaidContainmentTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
        config(['agora.paid_enforcement_verified' => false]);
    }

    private function ready(): void
    {
        config([
            'agora.paid_enforcement_verified' => true,
            'agora.rest.customer_id' => 'test-id',
            'agora.rest.customer_secret' => 'test-secret',
            'agora.ncs_secret' => 'test-ncs',
        ]);
    }

    public function test_paid_creation_fails_closed_for_each_missing_readiness_requirement_without_debit(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        foreach (['agora.paid_enforcement_verified', 'agora.rest.customer_id', 'agora.rest.customer_secret', 'agora.ncs_secret', 'agora.app_id', 'agora.app_certificate'] as $key) {
            $this->ready();
            config([$key => null]);
            $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'containment-00001'])->assertStatus(503);
        }
        $this->assertSame(1000, $this->coinBalance($boy));
        $this->assertSame(0, CallSession::query()->count());
    }

    public function test_paid_ringing_has_no_credentials_and_disabled_accept_and_renew_do_not_debit(): void
    {
        $this->ready();
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $data = $this->startVideoCall($boy, $girl);
        $id = $data['call']['id'];
        $this->assertNull($data['rtc']);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$id}/token")->assertStatus(409);
        config(['agora.paid_enforcement_verified' => false]);
        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/accept")->assertStatus(503);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$id}/token")->assertStatus(503);
        $this->assertSame(1000, $this->coinBalance($boy));
        $this->assertSame('ringing', CallSession::query()->findOrFail($id)->status);
    }

    public function test_paid_token_signed_privileges_are_bounded_by_funded_horizon(): void
    {
        $this->ready();
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->travel(59)->seconds();
        // The renewal prepays minute 2 (inside the lookahead window), so the token reaches the new funded horizon.
        $rtc = $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/token")->assertOk()->json('data.rtc');
        $call = $call->fresh();
        $this->assertSame(2, $call->billed_minutes);
        $token = new AccessToken2;
        $this->assertTrue($token->parse($rtc['token']));
        $this->assertTrue($token->verifySignature(self::APP_CERTIFICATE));
        $this->assertSame(61, $token->expire);
        $this->assertSame($call->funded_until->timestamp, $token->issueTs + $token->expire);
        $privileges = $token->getServices(ServiceRtc::SERVICE_TYPE)[0]->privileges;
        $this->assertCount(4, $privileges);
        foreach ($privileges as $expiry) {
            $this->assertLessThanOrEqual($call->funded_until->timestamp, $token->issueTs + $expiry);
        }
        $call->funded_until = now();
        $this->expectException(CallException::class);
        app(AgoraTokenService::class)->rtcFor($call, $boy);
    }

    public function test_audio_credentials_never_grant_video_to_either_participant_on_accept_or_renewal(): void
    {
        $this->ready();
        $boy = $this->boy(1000);
        $girl = $this->girl();

        foreach (['audio', 'video'] as $type) {
            $callId = $this->startVideoCall($boy, $girl, "media-{$type}-000001", $type)['call']['id'];
            $accepted = $this->actingAs($girl)->postJson("/api/v1/calls/{$callId}/accept")->assertOk();
            $call = CallSession::query()->findOrFail($callId);
            $this->assertSame($type === 'audio' ? 20 : 40, (int) $call->rate_coins_per_minute);

            $this->travel(10)->seconds();
            $signedTokens = [
                $accepted->json('data.rtc.token'),
                $this->actingAs($boy)->postJson("/api/v1/calls/{$callId}/token")->assertOk()->json('data.rtc.token'),
                $this->actingAs($girl)->postJson("/api/v1/calls/{$callId}/token")->assertOk()->json('data.rtc.token'),
            ];
            foreach ($signedTokens as $signed) {
                $token = new AccessToken2;
                $this->assertTrue($token->parse($signed));
                $this->assertTrue($token->verifySignature(self::APP_CERTIFICATE));
                $privileges = $token->getServices(ServiceRtc::SERVICE_TYPE)[0]->privileges;
                $this->assertArrayHasKey(ServiceRtc::PRIVILEGE_PUBLISH_AUDIO_STREAM, $privileges);
                if ($type === 'audio') {
                    $this->assertArrayNotHasKey(ServiceRtc::PRIVILEGE_PUBLISH_VIDEO_STREAM, $privileges);
                } else {
                    $this->assertArrayHasKey(ServiceRtc::PRIVILEGE_PUBLISH_VIDEO_STREAM, $privileges);
                }
            }

            $this->actingAs($boy)->postJson("/api/v1/calls/{$callId}/end")->assertOk();
        }
    }

    public function test_free_calls_remain_available_without_paid_readiness(): void
    {
        $boy = $this->boy();
        $girl = $this->girl(false);
        $data = $this->startVideoCall($boy, $girl);
        $this->assertNotEmpty($data['rtc']['token']);
    }

    public function test_random_call_can_find_a_free_host_when_paid_readiness_is_disabled(): void
    {
        $boy = $this->boy();
        $this->girl();
        $free = $this->girl(false);

        $this->actingAs($boy)->postJson('/api/v1/calls', [
            'type' => 'video', 'random' => true, 'idempotency_key' => 'random-free-000001',
        ])->assertCreated()->assertJsonPath('data.call.peer.id', $free->id);
    }

    public function test_disabled_readiness_stops_ongoing_call_without_another_debit(): void
    {
        $this->ready();
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        config(['agora.paid_enforcement_verified' => false]);
        $this->travel(61)->seconds();
        app(CallService::class)->settleNow($call->id);
        $this->assertSame(960, $this->coinBalance($boy));
        $this->assertSame('ended', $call->fresh()->status);
    }
}
