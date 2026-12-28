<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallSession;
use App\Models\PushDevice;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\WalletLedgerEntry;
use App\Support\Agora\AccessToken2;
use App\Support\Agora\ServiceRtc;
use App\Support\MemberPhoto;
use Carbon\Carbon;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

final class CallApiTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
        $this->seed(NotificationTemplateSeeder::class);
    }

    public function test_config_reports_enabled_and_exposes_only_the_public_app_id(): void
    {
        $boy = $this->boy();

        $response = $this->actingAs($boy)->getJson('/api/v1/calls/config')->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.app_id', self::APP_ID)
            ->assertJsonPath('data.ring_timeout_seconds', 45)
            ->assertJsonPath('data.heartbeat_interval_seconds', 15);
        $this->assertStringNotContainsString(self::APP_CERTIFICATE, $response->getContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_calls_require_authentication(): void
    {
        $this->getJson('/api/v1/calls/config')->assertUnauthorized();
        $this->postJson('/api/v1/calls', [])->assertUnauthorized();
        $this->getJson('/api/v1/calls/incoming')->assertUnauthorized();
    }

    public function test_disabled_agora_reports_disabled_blocks_mutations_and_keeps_history_readable(): void
    {
        $boy = $this->boy(200);
        $girl = $this->girl();
        $call = $this->startVideoCall($boy, $girl)['call'];

        config(['agora.app_id' => '', 'agora.app_certificate' => '']);

        $this->actingAs($boy)->getJson('/api/v1/calls/config')->assertOk()
            ->assertJsonPath('data.enabled', false)->assertJsonPath('data.app_id', null);
        $this->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000002'])
            ->assertStatus(503)->assertJsonPath('message', 'Calling is not configured yet.');
        foreach (['accept', 'reject', 'cancel', 'heartbeat', 'end', 'token'] as $action) {
            $this->postJson("/api/v1/calls/{$call['id']}/{$action}")->assertStatus(503)
                ->assertJsonPath('message', 'Calling is not configured yet.');
        }
        $this->getJson('/api/v1/calls')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/calls/{$call['id']}")->assertOk()->assertJsonPath('data.call.id', $call['id']);
        $this->assertSame(1, CallSession::query()->count());
    }

    public function test_an_unusable_certificate_is_treated_as_not_configured(): void
    {
        config(['agora.app_certificate' => 'not-a-valid-certificate']);

        $this->actingAs($this->boy())->getJson('/api/v1/calls/config')->assertOk()->assertJsonPath('data.enabled', false);
    }

    public function test_create_direct_call_returns_the_call_and_a_participant_token(): void
    {
        $boy = $this->boy(100);
        $girl = $this->girl();
        $girl->forceFill(['name' => 'Ananya'])->save();

        $response = $this->actingAs($boy)->postJson('/api/v1/calls', [
            'type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000001',
        ])->assertCreated()
            ->assertJsonPath('data.call.type', 'video')
            ->assertJsonPath('data.call.mode', 'direct')
            ->assertJsonPath('data.call.status', 'ringing')
            ->assertJsonPath('data.call.direction', 'outgoing')
            ->assertJsonPath('data.call.peer.id', $girl->id)
            ->assertJsonPath('data.call.peer.name', 'Ananya')
            ->assertJsonPath('data.call.peer.role', 'girl')
            ->assertJsonPath('data.call.peer.age', 25)
            ->assertJsonPath('data.call.peer.photo', MemberPhoto::url($girl->fresh()))
            ->assertJsonPath('data.call.rate_coins_per_minute', 40)
            ->assertJsonPath('data.call.is_billable', true)
            ->assertJsonPath('data.call.billed_minutes', 0)
            ->assertJsonPath('data.call.coins_charged', 0)
            ->assertJsonPath('data.call.duration_seconds', 0)
            ->assertJsonPath('data.call.billing.balance', 100)
            ->assertJsonPath('data.call.billing.low_balance', false)
            ->assertJsonPath('data.call.billing.funded_until', null)
            ->assertJsonPath('data.call.earnings', null)
            ->assertJsonPath('data.rtc', null);

        $call = CallSession::query()->firstOrFail();
        $this->assertMatchesRegularExpression('/\Alvz_'.$call->id.'_[a-z0-9]{12}\z/', $call->channel_name);
        $this->assertSame('30.00', $call->commission_percentage);
        $this->assertSame(200_000, $call->coin_value_micro_inr);
        $this->assertNotNull($call->host_call_plan_id);
        $this->assertSame(now()->addSeconds(45)->timestamp, $call->ring_expires_at->timestamp);
        $this->assertSame(100, $this->coinBalance($boy), 'Creating a call must not charge.');

    }

    public function test_create_by_profile_key_and_invalid_keys(): void
    {
        $boy = $this->boy(100);
        $girl = $this->girl();

        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'audio', 'profile_key' => $this->profileKey($girl), 'idempotency_key' => 'call-key-000001'])
            ->assertCreated()->assertJsonPath('data.call.peer.id', $girl->id)->assertJsonPath('data.call.rate_coins_per_minute', 20);

        $this->postJson('/api/v1/calls', ['type' => 'audio', 'profile_key' => 'AAAA-garbage_key', 'idempotency_key' => 'call-key-000002'])->assertNotFound();
        $this->postJson('/api/v1/calls', ['type' => 'audio', 'profile_key' => 'not valid!', 'idempotency_key' => 'call-key-000003'])->assertNotFound();
        $this->postJson('/api/v1/calls', ['type' => 'audio', 'callee_id' => 999999, 'idempotency_key' => 'call-key-000004'])->assertNotFound();
        $this->assertSame(1, CallSession::query()->count());
    }

    public function test_create_validates_the_request_shape(): void
    {
        $boy = $this->boy(100);
        $girl = $this->girl();
        $this->actingAs($boy);

        $this->postJson('/api/v1/calls', [])->assertUnprocessable()->assertJsonValidationErrors(['type', 'idempotency_key']);
        $this->postJson('/api/v1/calls', ['type' => 'hologram', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000001'])->assertJsonValidationErrors('type');
        $this->postJson('/api/v1/calls', ['type' => 'video', 'idempotency_key' => 'call-key-000001'])->assertJsonValidationErrors('callee_id');
        $this->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000001'])->assertJsonValidationErrors('random');
        $this->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'profile_key' => $this->profileKey($girl), 'idempotency_key' => 'call-key-000001'])->assertJsonValidationErrors('profile_key');
        $this->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'short'])->assertJsonValidationErrors('idempotency_key');
        $this->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'bad key with spaces'])->assertJsonValidationErrors('idempotency_key');
        $this->assertSame(0, CallSession::query()->count());
    }

    public function test_create_is_throttled(): void
    {
        $boy = $this->boy();
        $this->actingAs($boy);

        foreach (range(1, 10) as $attempt) {
            $this->postJson('/api/v1/calls', [])->assertUnprocessable();
        }
        $this->postJson('/api/v1/calls', [])->assertTooManyRequests();
    }

    public function test_only_members_may_call_hosts(): void
    {
        $boy = $this->boy(100);
        $girl = $this->girl();
        $otherBoy = $this->boy(100);
        $otherGirl = $this->girl();

        $this->actingAs($girl)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $boy->id, 'idempotency_key' => 'call-key-000001'])->assertForbidden();
        $this->actingAs($girl)->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'idempotency_key' => 'call-key-000002'])->assertForbidden();
        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $otherBoy->id, 'idempotency_key' => 'call-key-000003'])->assertNotFound(); // C8: one generic answer
        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $otherGirl->id, 'idempotency_key' => 'call-key-000004'])->assertCreated();
        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $boy->id, 'idempotency_key' => 'call-key-000005'])->assertNotFound();
        $this->assertSame(1, CallSession::query()->count());
    }

    public function test_ineligible_accounts_and_blocks_are_refused(): void
    {
        $boy = $this->boy(500);
        $unverified = $this->girl(true, ['is_verified' => false]);
        $suspended = $this->girl(true, ['status' => 'suspended']);
        $blockedByHost = $this->girl();
        $blockedByMember = $this->girl();
        $this->block($blockedByHost, $boy);
        $this->block($boy, $blockedByMember);
        $this->actingAs($boy);

        // C8: unverified, suspended and blocked callees all get the same generic 404, so a raw id cannot probe account facts.
        foreach ([$unverified, $suspended, $blockedByHost, $blockedByMember] as $index => $target) {
            $this->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $target->id, 'idempotency_key' => 'call-key-00000'.$index])
                ->assertNotFound()->assertJsonPath('message', 'This member is not available for calls.');
        }

        $minor = $this->girl();
        $minor->profile->forceFill(['date_of_birth' => now()->subYears(17)->toDateString()])->save();
        $this->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $minor->id, 'idempotency_key' => 'call-key-000010'])->assertNotFound();

        $underageCaller = $this->boy(500);
        $underageCaller->profile->forceFill(['date_of_birth' => now()->subYears(16)->toDateString()])->save();
        $this->actingAs($underageCaller)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $this->girl()->id, 'idempotency_key' => 'call-key-000011'])->assertForbidden();
        $this->assertSame(0, CallSession::query()->count());
    }

    public function test_availability_rules_return_409(): void
    {
        $boy = $this->boy(500);
        $offline = $this->girl(true, ['presence_status' => 'offline']);
        $audioOff = $this->girl(true, ['audio_call_enabled' => false]);
        $planless = $this->girl(true, ['host_call_plan_id' => null]);
        $this->actingAs($boy);

        $this->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $offline->id, 'idempotency_key' => 'call-key-000001'])
            ->assertConflict()->assertJsonPath('message', 'This host is offline right now.');
        $this->postJson('/api/v1/calls', ['type' => 'audio', 'callee_id' => $audioOff->id, 'idempotency_key' => 'call-key-000002'])
            ->assertConflict()->assertJsonPath('message', 'This host is not accepting audio calls right now.');
        $this->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $audioOff->id, 'idempotency_key' => 'call-key-000003'])->assertCreated();
        $this->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $planless->id, 'idempotency_key' => 'call-key-000004'])->assertConflict();
    }

    public function test_busy_rule_covers_both_participants_and_clears_when_the_call_ends(): void
    {
        $boy = $this->boy(500);
        $otherBoy = $this->boy(500);
        $girl = $this->girl();
        $otherGirl = $this->girl();

        $first = $this->startVideoCall($boy, $girl)['call'];

        $this->actingAs($otherBoy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000002'])
            ->assertConflict()->assertJsonPath('message', 'This host is busy on another call.');
        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $otherGirl->id, 'idempotency_key' => 'call-key-000003'])
            ->assertConflict()->assertJsonPath('message', 'You are already in a call.');

        $this->actingAs($boy)->postJson("/api/v1/calls/{$first['id']}/cancel")->assertOk();
        $this->actingAs($otherBoy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000002'])->assertCreated();
        $this->assertSame(2, CallSession::query()->count());
    }

    public function test_an_expired_ringing_call_no_longer_blocks_a_new_call(): void
    {
        $boy = $this->boy(500);
        $otherBoy = $this->boy(500);
        $girl = $this->girl();
        $stale = $this->startVideoCall($boy, $girl)['call'];

        $this->travel(46)->seconds();

        $this->actingAs($otherBoy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000002'])->assertCreated();
        $this->assertSame('missed', CallSession::query()->findOrFail($stale['id'])->status);
        $this->assertSame(1, UserNotification::query()->where('user_id', $girl->id)->count());
    }

    public function test_insufficient_coins_return_422_without_creating_a_call(): void
    {
        $girl = $this->girl();
        $poor = $this->boy(10);
        $broke = $this->boy();

        $this->actingAs($poor)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000001'])
            ->assertUnprocessable()
            ->assertJsonPath('required_coins', 40)->assertJsonPath('balance', 10)
            ->assertJsonValidationErrors('coins');
        $this->actingAs($broke)->postJson('/api/v1/calls', ['type' => 'audio', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000002'])
            ->assertUnprocessable()->assertJsonPath('required_coins', 20)->assertJsonPath('balance', 0);
        $this->assertSame(0, CallSession::query()->count());

        $this->fund($poor, 40);
        $this->actingAs($poor)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000001'])->assertCreated();
    }

    public function test_replaying_the_idempotency_key_returns_the_same_call(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();

        $first = $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000001'])->assertCreated();
        $replay = $this->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000001'])->assertOk();

        $this->assertSame($first->json('data.call.id'), $replay->json('data.call.id'));
        $this->assertNull($first->json('data.rtc'));
        $this->assertNull($replay->json('data.rtc'));
        $this->assertSame(1, CallSession::query()->count());

        $this->postJson('/api/v1/calls', ['type' => 'audio', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000001'])
            ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');

        // The same key from another member is an unrelated request.
        $other = $this->boy(500);
        $otherGirl = $this->girl();
        $this->actingAs($other)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $otherGirl->id, 'idempotency_key' => 'call-key-000001'])->assertCreated();
    }

    public function test_a_replayed_key_for_a_finished_call_returns_no_rtc_credentials(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->startVideoCall($boy, $girl)['call'];
        $this->postJson("/api/v1/calls/{$call['id']}/cancel")->assertOk();

        $this->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000001'])
            ->assertOk()->assertJsonPath('data.call.status', 'cancelled')->assertJsonPath('data.rtc', null);
    }

    public function test_random_call_picks_an_eligible_online_host_and_skips_everyone_else(): void
    {
        $boy = $this->boy(500);
        $eligible = $this->girl();
        $this->girl(true, ['presence_status' => 'offline']);
        $this->girl(true, ['video_call_enabled' => false]);
        $this->girl(true, ['is_verified' => false]);
        $this->girl(true, ['profile_image_path' => null]);
        $this->girl(true, ['host_call_plan_id' => null]);
        $blocked = $this->girl();
        $this->block($blocked, $boy);
        $busy = $this->girl();
        $this->actingAs($this->boy(500))->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $busy->id, 'idempotency_key' => 'other-key-000001'])->assertCreated();

        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'idempotency_key' => 'call-key-000001'])
            ->assertCreated()
            ->assertJsonPath('data.call.mode', 'random')
            ->assertJsonPath('data.call.peer.id', $eligible->id);
    }

    public function test_random_call_may_pick_a_free_host_and_returns_409_when_nobody_is_available(): void
    {
        $boy = $this->boy();
        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'idempotency_key' => 'call-key-000001'])
            ->assertConflict();

        $free = $this->girl(false);
        $this->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'idempotency_key' => 'call-key-000001'])
            ->assertCreated()->assertJsonPath('data.call.peer.id', $free->id)
            ->assertJsonPath('data.call.is_billable', false)->assertJsonPath('data.call.rate_coins_per_minute', 0)
            ->assertJsonPath('data.call.billing', null);
    }

    public function test_random_call_prefers_a_host_the_member_can_afford_and_reports_missing_coins_otherwise(): void
    {
        $boy = $this->boy(25);
        $paid = $this->girl();

        // 25 coins cover an audio minute (20) but not a video minute (40).
        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'idempotency_key' => 'call-key-000001'])
            ->assertUnprocessable()->assertJsonPath('required_coins', 40)->assertJsonPath('balance', 25);
        $this->postJson('/api/v1/calls', ['type' => 'audio', 'random' => true, 'idempotency_key' => 'call-key-000002'])
            ->assertCreated()->assertJsonPath('data.call.peer.id', $paid->id);

        $free = $this->girl(false);
        $otherBoy = $this->boy(0);
        $this->actingAs($otherBoy)->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'idempotency_key' => 'call-key-000003'])
            ->assertCreated()->assertJsonPath('data.call.peer.id', $free->id);
    }

    public function test_incoming_is_visible_only_to_the_callee_and_stops_after_the_ring_timeout(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->startVideoCall($boy, $girl)['call'];

        $this->actingAs($boy)->getJson('/api/v1/calls/incoming')->assertOk()->assertJsonPath('data', null);
        $this->actingAs($this->girl())->getJson('/api/v1/calls/incoming')->assertOk()->assertJsonPath('data', null);
        $incoming = $this->actingAs($girl)->getJson('/api/v1/calls/incoming')->assertOk()
            ->assertJsonPath('data.id', $call['id'])
            ->assertJsonPath('data.direction', 'incoming')
            ->assertJsonPath('data.peer.id', $boy->id)
            ->assertJsonPath('data.billing', null)
            ->assertJsonPath('data.earnings.paise', 0);
        $this->assertStringNotContainsString('"token"', $incoming->getContent());

        $this->travel(46)->seconds();
        $this->getJson('/api/v1/calls/incoming')->assertOk()->assertJsonPath('data', null);
        $this->assertSame('missed', CallSession::query()->findOrFail($call['id'])->status);
    }

    public function test_incoming_returns_the_newest_unexpired_ringing_call(): void
    {
        $girl = $this->girl();
        $first = $this->boy(500);
        $second = $this->boy(500);
        $oldId = $this->startVideoCall($first, $girl)['call']['id'];
        CallSession::query()->whereKey($oldId)->update(['ring_expires_at' => now()->addSeconds(1)]);
        $this->travel(2)->seconds();
        $newId = $this->startVideoCall($second, $girl, 'call-key-000002')['call']['id'];

        $this->actingAs($girl)->getJson('/api/v1/calls/incoming')->assertOk()->assertJsonPath('data.id', $newId);
        $this->assertSame('missed', CallSession::query()->findOrFail($oldId)->status);
    }

    public function test_accept_charges_minute_one_and_returns_the_callee_credentials(): void
    {
        $boy = $this->boy(100);
        $girl = $this->girl();
        $call = $this->startVideoCall($boy, $girl)['call'];

        $response = $this->actingAs($girl)->postJson("/api/v1/calls/{$call['id']}/accept")->assertOk()
            ->assertJsonPath('data.call.status', 'ongoing')
            ->assertJsonPath('data.call.direction', 'incoming')
            ->assertJsonPath('data.call.billed_minutes', 1)
            ->assertJsonPath('data.call.coins_charged', 40)
            ->assertJsonPath('data.call.billing', null)
            ->assertJsonPath('data.call.earnings.paise', 240)
            ->assertJsonPath('data.call.earnings.amount', '2.40')
            ->assertJsonPath('data.rtc.uid', $girl->id)
            ->assertJsonPath('data.rtc.channel', CallSession::query()->findOrFail($call['id'])->channel_name);

        $token = new AccessToken2;
        $this->assertTrue($token->parse($response->json('data.rtc.token')));
        $this->assertTrue($token->verifySignature(self::APP_CERTIFICATE));
        $this->assertSame((string) $girl->id, $token->getServices(ServiceRtc::SERVICE_TYPE)[0]->uid);

        $this->assertSame(60, $this->coinBalance($boy));
        $this->assertSame(240, $this->earningsBalance($girl));
        $row = CallSession::query()->findOrFail($call['id']);
        $this->assertSame(now()->timestamp, $row->answered_at->timestamp);
        $this->assertSame(now()->addMinute()->timestamp, $row->funded_until->timestamp);

        $this->actingAs($boy)->getJson("/api/v1/calls/{$call['id']}")->assertOk()
            ->assertJsonPath('data.call.billing.balance', 60)
            ->assertJsonPath('data.call.billing.seconds_remaining', 60)
            ->assertJsonPath('data.call.earnings', null);
    }

    public function test_accept_is_restricted_to_the_callee_and_is_idempotent(): void
    {
        $boy = $this->boy(200);
        $girl = $this->girl();
        $call = $this->startVideoCall($boy, $girl)['call'];

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call['id']}/accept")->assertForbidden();
        $this->actingAs($this->girl())->postJson("/api/v1/calls/{$call['id']}/accept")->assertNotFound();
        $this->assertSame(200, $this->coinBalance($boy));

        $this->actingAs($girl)->postJson("/api/v1/calls/{$call['id']}/accept")->assertOk();
        $again = $this->postJson("/api/v1/calls/{$call['id']}/accept")->assertOk()->assertJsonPath('data.call.billed_minutes', 1);
        $this->assertNotEmpty($again->json('data.rtc.token'));

        $this->assertSame(160, $this->coinBalance($boy));
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'call_minute')->count());
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'call_minute_earning')->count());
    }

    public function test_accept_after_the_ring_timeout_marks_the_call_missed_and_notifies_the_callee_once(): void
    {
        $boy = $this->boy(200);
        $girl = $this->girl();
        $call = $this->startVideoCall($boy, $girl)['call'];

        $this->travel(46)->seconds();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call['id']}/accept")->assertConflict();
        $this->postJson("/api/v1/calls/{$call['id']}/accept")->assertConflict();

        $row = CallSession::query()->findOrFail($call['id']);
        $this->assertSame('missed', $row->status);
        $this->assertSame('timeout', $row->end_reason);
        $this->assertSame(200, $this->coinBalance($boy));
        $this->assertSame(1, UserNotification::query()->count());
        $notification = UserNotification::query()->firstOrFail();
        $this->assertSame($girl->id, $notification->user_id);
        $this->assertNull($notification->campaign_run_id);
        $this->assertSame('Missed call', $notification->title);
        $this->assertSame('You missed a call. Someone tried to reach you.', $notification->message);

        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('data.0.title', 'Missed call')->assertJsonPath('meta.unread_count', 1);
    }

    public function test_accept_fails_the_call_when_the_caller_can_no_longer_pay(): void
    {
        $boy = $this->boy(40);
        $girl = $this->girl();
        $call = $this->startVideoCall($boy, $girl)['call'];
        $this->fund($boy, 10);

        $this->actingAs($girl)->postJson("/api/v1/calls/{$call['id']}/accept")->assertUnprocessable()
            ->assertJsonPath('required_coins', 40)->assertJsonPath('balance', 10);

        $row = CallSession::query()->findOrFail($call['id']);
        $this->assertSame('failed', $row->status);
        $this->assertSame('insufficient_balance', $row->end_reason);
        $this->assertNull($row->answered_at);
        $this->assertSame(0, $row->billed_minutes);
        $this->assertSame(10, $this->coinBalance($boy));
        $this->assertSame(0, $this->earningsBalance($girl));
    }

    public function test_accept_fails_the_call_when_a_block_appears_after_ringing(): void
    {
        $boy = $this->boy(200);
        $girl = $this->girl();
        $call = $this->startVideoCall($boy, $girl)['call'];
        $this->block($boy, $girl);

        $this->actingAs($girl)->postJson("/api/v1/calls/{$call['id']}/accept")->assertForbidden();
        $this->assertSame('blocked', CallSession::query()->findOrFail($call['id'])->end_reason);
        $this->assertSame(200, $this->coinBalance($boy));
    }

    public function test_reject_and_cancel_transitions_and_permissions(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $outsider = $this->girl();

        $first = $this->startVideoCall($boy, $girl)['call']['id'];
        $this->actingAs($boy)->postJson("/api/v1/calls/{$first}/reject")->assertForbidden();
        $this->actingAs($outsider)->postJson("/api/v1/calls/{$first}/reject")->assertNotFound();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$first}/cancel")->assertForbidden();
        $this->actingAs($outsider)->postJson("/api/v1/calls/{$first}/cancel")->assertNotFound();

        $this->actingAs($girl)->postJson("/api/v1/calls/{$first}/reject")->assertOk()
            ->assertJsonPath('data.call.status', 'rejected')->assertJsonPath('data.call.end_reason', 'rejected');
        $this->postJson("/api/v1/calls/{$first}/reject")->assertOk()->assertJsonPath('data.call.status', 'rejected');
        $this->actingAs($boy)->postJson("/api/v1/calls/{$first}/cancel")->assertConflict();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$first}/accept")->assertConflict();

        $second = $this->startVideoCall($boy, $girl, 'call-key-000002')['call']['id'];
        $this->actingAs($boy)->postJson("/api/v1/calls/{$second}/cancel")->assertOk()
            ->assertJsonPath('data.call.status', 'cancelled')->assertJsonPath('data.call.end_reason', 'cancelled');
        $this->postJson("/api/v1/calls/{$second}/cancel")->assertOk()->assertJsonPath('data.call.status', 'cancelled');
        $this->actingAs($girl)->postJson("/api/v1/calls/{$second}/reject")->assertConflict();

        $third = $this->startVideoCall($boy, $girl, 'call-key-000003')['call']['id'];
        $this->actingAs($girl)->postJson("/api/v1/calls/{$third}/accept")->assertOk();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$third}/cancel")->assertConflict();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$third}/reject")->assertConflict();

        $this->assertSame(460, $this->coinBalance($boy), 'Only the accepted call is charged.');
    }

    public function test_call_details_and_actions_are_hidden_from_non_participants(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->startVideoCall($boy, $girl)['call']['id'];
        $stranger = $this->boy(500);

        $this->actingAs($stranger);
        $this->getJson("/api/v1/calls/{$call}")->assertNotFound();
        foreach (['heartbeat', 'end', 'token', 'accept', 'cancel', 'reject'] as $action) {
            $this->postJson("/api/v1/calls/{$call}/{$action}")->assertNotFound();
        }
        $this->getJson('/api/v1/calls')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/calls/999999')->assertNotFound();
    }

    public function test_token_endpoint_serves_participants_of_open_calls_only(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->startVideoCall($boy, $girl)['call']['id'];

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call}/token")->assertConflict();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call}/token")->assertConflict();

        $this->postJson("/api/v1/calls/{$call}/accept")->assertOk();
        $this->postJson("/api/v1/calls/{$call}/token")->assertOk()->assertJsonPath('data.rtc.uid', $girl->id);
        $this->actingAs($this->boy())->postJson("/api/v1/calls/{$call}/token")->assertNotFound();

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call}/end")->assertOk();
        $this->postJson("/api/v1/calls/{$call}/token")->assertConflict();
    }

    public function test_end_by_either_side_is_idempotent_and_ringing_calls_map_to_cancel_or_reject(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();

        $ringing = $this->startVideoCall($boy, $girl)['call']['id'];
        $this->actingAs($boy)->postJson("/api/v1/calls/{$ringing}/end")->assertOk()->assertJsonPath('data.call.status', 'cancelled');

        $ringing2 = $this->startVideoCall($boy, $girl, 'call-key-000002')['call']['id'];
        $this->actingAs($girl)->postJson("/api/v1/calls/{$ringing2}/end")->assertOk()->assertJsonPath('data.call.status', 'rejected');

        $byCallee = $this->answeredCall($boy, $girl, 'video', 'call-key-000003');
        $this->travel(11)->seconds(); // Past the 10 s short-call grace, so minute 1 stays charged.
        $this->actingAs($girl)->postJson("/api/v1/calls/{$byCallee->id}/end", ['reason' => 'hangup'])->assertOk()
            ->assertJsonPath('data.call.status', 'ended')->assertJsonPath('data.call.end_reason', 'hangup')
            ->assertJsonPath('data.call.duration_seconds', 11);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$byCallee->id}/end")->assertOk()->assertJsonPath('data.call.duration_seconds', 11);
        $this->assertSame($girl->id, $byCallee->fresh()->ended_by_user_id);

        $byCaller = $this->answeredCall($boy, $girl, 'video', 'call-key-000004');
        $this->actingAs($boy)->postJson("/api/v1/calls/{$byCaller->id}/end", ['reason' => 'connection_lost'])->assertOk()
            ->assertJsonPath('data.call.end_reason', 'connection_lost');
        $this->postJson("/api/v1/calls/{$byCaller->id}/end", ['reason' => 'because'])->assertUnprocessable()->assertJsonValidationErrors('reason');
    }

    public function test_a_call_route_keeps_an_online_girls_last_seen_fresh(): void
    {
        $girl = $this->girl(true, ['last_seen_at' => now()->subMinutes(30)]);

        $this->actingAs($girl)->getJson('/api/v1/calls/incoming')->assertOk();

        $this->assertTrue($girl->fresh()->last_seen_at->greaterThan(now()->subMinute()));
    }

    public function test_heartbeat_records_the_participants_last_seen_time(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        $this->travel(15)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()->assertJsonPath('data.call.status', 'ongoing');
        $row = $call->fresh();
        $this->assertSame(now()->timestamp, $row->caller_last_seen_at->timestamp);
        $this->assertSame($call->answered_at->timestamp, $row->callee_last_seen_at->timestamp);

        $this->travel(5)->seconds();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->assertSame(now()->timestamp, $call->fresh()->callee_last_seen_at->timestamp);
    }

    public function test_call_payload_carries_millisecond_answer_and_server_clock(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $ringing = $this->startVideoCall($boy, $girl)['call'];
        $this->assertNull($ringing['answered_at_ms']);
        $this->assertIsInt($ringing['server_time_ms']);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$ringing['id']}/end")->assertOk();

        $call = $this->answeredCall($boy, $girl, 'video', 'call-key-000009');
        $answeredMs = $call->answered_at->getTimestamp() * 1000 + 250;
        $call->forceFill(['answered_at' => Carbon::createFromTimestampMs($answeredMs)])->save();
        $this->travel(3)->seconds();

        $payload = $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()->json('data.call');
        $this->assertSame($answeredMs, $payload['answered_at_ms']);
        $this->assertSame(now()->getTimestampMs(), $payload['server_time_ms']);
    }

    public function test_heartbeats_every_fifteen_seconds_from_both_participants_are_never_throttled(): void
    {
        $boy = $this->boy(2000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        // Ten minutes of 15s heartbeats from both sides, each in a fresh minute of rate-limit time.
        foreach (range(1, 40) as $beat) {
            $this->travel(15)->seconds();
            $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
            $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        }
        $this->assertSame('ongoing', $call->fresh()->status);
        $this->assertSame(11, $call->fresh()->billed_minutes);
    }

    public function test_history_is_paginated_and_payloads_are_private_to_each_side(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        foreach (range(1, 3) as $index) {
            $call = $this->answeredCall($boy, $girl, 'video', 'call-key-00000'.$index);
            $this->travel(11)->seconds(); // Past the 10 s short-call grace, so each call keeps its minute.
            $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        }
        $stranger = $this->boy(1000);

        $page = $this->actingAs($boy)->getJson('/api/v1/calls?per_page=2')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3)->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.current_page', 1)->assertJsonPath('meta.last_page', 2);
        $this->assertGreaterThan($page->json('data.1.id'), $page->json('data.0.id'), 'Newest first.');
        $this->getJson('/api/v1/calls?per_page=2&page=2')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/calls?per_page=500')->assertUnprocessable();

        foreach ($page->json('data') as $entry) {
            $this->assertSame('outgoing', $entry['direction']);
            $this->assertNull($entry['earnings'], 'The caller never sees host earnings.');
            $this->assertSame(880, $entry['billing']['balance']);
        }

        $hostPage = $this->actingAs($girl)->getJson('/api/v1/calls')->assertOk()->assertJsonCount(3, 'data');
        foreach ($hostPage->json('data') as $entry) {
            $this->assertSame('incoming', $entry['direction']);
            $this->assertNull($entry['billing'], 'The callee never sees the caller balance.');
            $this->assertSame(240, $entry['earnings']['paise']);
            $this->assertSame($boy->id, $entry['peer']['id']);
        }
        $this->assertStringNotContainsString('"token"', $hostPage->getContent());

        $this->actingAs($stranger)->getJson('/api/v1/calls')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0);
    }

    public function test_free_hosts_are_never_billed_and_expose_no_money_fields(): void
    {
        $boy = $this->boy();
        $girl = $this->girl(false);

        $created = $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000001'])
            ->assertCreated()->assertJsonPath('data.call.is_billable', false)->assertJsonPath('data.call.billing', null);
        $id = $created->json('data.call.id');
        $this->assertNull(CallSession::query()->findOrFail($id)->commission_percentage);

        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/accept")->assertOk()
            ->assertJsonPath('data.call.billed_minutes', 0)->assertJsonPath('data.call.earnings', null);
        foreach (range(1, 12) as $beat) {
            $this->travel(15)->seconds();
            $this->actingAs($boy)->postJson("/api/v1/calls/{$id}/heartbeat")->assertOk();
            $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/heartbeat")->assertOk();
        }
        $this->travel(5)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$id}/end")->assertOk()->assertJsonPath('data.call.duration_seconds', 185);

        $row = CallSession::query()->findOrFail($id);
        $this->assertSame(0, $row->billed_minutes);
        $this->assertNull($row->funded_until);
        $this->assertDatabaseCount('wallet_ledger_entries', 0);
    }

    public function test_hiding_a_finished_call_is_per_participant_and_never_deletes_the_row(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        $balance = $this->coinBalance($boy);

        $this->actingAs($boy)->getJson('/api/v1/calls')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($girl)->getJson('/api/v1/calls')->assertOk()->assertJsonCount(1, 'data');

        // The caller hides: gone from the caller's history only, still readable by id, billing untouched.
        $this->actingAs($boy)->deleteJson("/api/v1/calls/{$call->id}")->assertOk()
            ->assertJsonPath('data', ['id' => $call->id, 'hidden' => true])
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->getJson('/api/v1/calls')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0);
        $this->getJson("/api/v1/calls/{$call->id}")->assertOk()->assertJsonPath('data.call.id', $call->id)->assertJsonPath('data.call.status', 'ended');
        $this->actingAs($girl)->getJson('/api/v1/calls')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $call->id);

        $row = CallSession::query()->findOrFail($call->id);
        $this->assertNotNull($row->caller_hidden_at);
        $this->assertNull($row->callee_hidden_at);
        $this->assertSame($balance, $this->coinBalance($boy));
        $this->assertSame('ended', $row->status);

        // The callee hides independently.
        $this->actingAs($girl)->deleteJson("/api/v1/calls/{$call->id}")->assertOk()->assertJsonPath('data', ['id' => $call->id, 'hidden' => true]);
        $this->getJson('/api/v1/calls')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/calls/{$call->id}")->assertOk();
        $this->assertNotNull($row->fresh()->callee_hidden_at);
        $this->assertSame(1, CallSession::query()->count());
    }

    public function test_hiding_only_removes_the_chosen_call_and_the_callee_can_hide_first(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $first = $this->startVideoCall($boy, $girl)['call']['id'];
        $this->actingAs($girl)->postJson("/api/v1/calls/{$first}/reject")->assertOk();
        $second = $this->startVideoCall($boy, $girl, 'call-key-000002')['call']['id'];
        $this->actingAs($boy)->postJson("/api/v1/calls/{$second}/cancel")->assertOk();

        $this->actingAs($girl)->deleteJson("/api/v1/calls/{$first}")->assertOk();

        $this->getJson('/api/v1/calls')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $second);
        $this->actingAs($boy)->getJson('/api/v1/calls')->assertOk()->assertJsonCount(2, 'data');
        $row = CallSession::query()->findOrFail($first);
        $this->assertNull($row->caller_hidden_at);
        $this->assertNotNull($row->callee_hidden_at);
    }

    public function test_every_terminal_status_can_be_hidden(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $this->actingAs($boy);

        foreach (['ended', 'rejected', 'missed', 'cancelled', 'failed'] as $index => $status) {
            $call = CallSession::query()->create([
                'caller_id' => $boy->id, 'callee_id' => $girl->id, 'type' => 'video', 'status' => $status,
                'channel_name' => 'lvz_terminal_'.$index, 'idempotency_key' => 'terminal-key-'.$index,
            ]);
            $this->deleteJson("/api/v1/calls/{$call->id}")->assertOk()->assertJsonPath('data.hidden', true);
        }
        $this->getJson('/api/v1/calls')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_hiding_is_idempotent_and_keeps_the_first_hidden_time(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->startVideoCall($boy, $girl)['call']['id'];
        $this->postJson("/api/v1/calls/{$call}/cancel")->assertOk();

        $this->deleteJson("/api/v1/calls/{$call}")->assertOk();
        $hiddenAt = CallSession::query()->findOrFail($call)->caller_hidden_at;
        $this->travel(30)->seconds();
        $this->deleteJson("/api/v1/calls/{$call}")->assertOk()->assertJsonPath('data', ['id' => $call, 'hidden' => true]);

        $this->assertTrue($hiddenAt->equalTo(CallSession::query()->findOrFail($call)->caller_hidden_at));
    }

    public function test_a_call_that_is_still_ringing_or_ongoing_cannot_be_hidden(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->startVideoCall($boy, $girl)['call']['id'];

        foreach ([$boy, $girl] as $who) {
            $this->actingAs($who)->deleteJson("/api/v1/calls/{$call}")->assertConflict()
                ->assertJsonPath('message', 'You can remove a call after it has ended.');
        }

        $this->actingAs($girl)->postJson("/api/v1/calls/{$call}/accept")->assertOk();
        foreach ([$boy, $girl] as $who) {
            $this->actingAs($who)->deleteJson("/api/v1/calls/{$call}")->assertConflict()
                ->assertJsonPath('message', 'You can remove a call after it has ended.');
        }
        $row = CallSession::query()->findOrFail($call);
        $this->assertNull($row->caller_hidden_at);
        $this->assertNull($row->callee_hidden_at);
        $this->assertSame('ongoing', $row->status);
        $this->actingAs($boy)->getJson('/api/v1/calls')->assertOk()->assertJsonCount(1, 'data');

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call}/end")->assertOk();
        $this->deleteJson("/api/v1/calls/{$call}")->assertOk();
    }

    public function test_a_ringing_call_whose_ring_time_ran_out_is_settled_to_missed_and_can_be_hidden(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->startVideoCall($boy, $girl)['call']['id'];

        $this->travel(46)->seconds();
        $this->actingAs($girl)->deleteJson("/api/v1/calls/{$call}")->assertOk()->assertJsonPath('data.hidden', true);

        $this->assertSame('missed', CallSession::query()->findOrFail($call)->status);
        $this->getJson('/api/v1/calls')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_hiding_is_hidden_from_non_participants_and_requires_authentication(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->startVideoCall($boy, $girl)['call']['id'];
        $this->postJson("/api/v1/calls/{$call}/cancel")->assertOk();

        $this->actingAs($this->boy(500))->deleteJson("/api/v1/calls/{$call}")->assertNotFound();
        $this->actingAs($this->girl())->deleteJson("/api/v1/calls/{$call}")->assertNotFound();
        $this->deleteJson('/api/v1/calls/999999')->assertNotFound();
        $row = CallSession::query()->findOrFail($call);
        $this->assertNull($row->caller_hidden_at);
        $this->assertNull($row->callee_hidden_at);

        $this->app['auth']->forgetGuards();
        $this->deleteJson("/api/v1/calls/{$call}")->assertUnauthorized();
    }

    public function test_hiding_is_throttled_like_other_call_mutations(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->startVideoCall($boy, $girl)['call']['id'];
        $this->postJson("/api/v1/calls/{$call}/cancel")->assertOk();

        foreach (range(1, 20) as $attempt) {
            $this->deleteJson("/api/v1/calls/{$call}")->assertOk();
        }
        $this->deleteJson("/api/v1/calls/{$call}")->assertTooManyRequests();
    }

    public function test_random_call_with_a_matched_profile_key_calls_that_host_in_random_mode(): void
    {
        $boy = $this->boy(500);
        $others = [$this->girl(), $this->girl(), $this->girl(false)];
        $matched = $this->girl();

        $response = $this->actingAs($boy)->postJson('/api/v1/calls', [
            'type' => 'video', 'random' => true, 'profile_key' => $this->profileKey($matched), 'idempotency_key' => 'call-key-000001',
        ])->assertCreated()
            ->assertJsonPath('data.call.mode', 'random')
            ->assertJsonPath('data.call.status', 'ringing')
            ->assertJsonPath('data.call.peer.id', $matched->id)
            ->assertJsonPath('data.call.rate_coins_per_minute', 40)
            ->assertJsonPath('data.call.is_billable', true)
            ->assertJsonPath('data.rtc', null);

        $row = CallSession::query()->findOrFail($response->json('data.call.id'));
        $this->assertSame('random', $row->mode);
        $this->assertSame($matched->id, $row->callee_id);
        $this->assertSame(1, CallSession::query()->count());
        $this->assertSame(500, $this->coinBalance($boy), 'Creating a call must not charge.');
        $this->assertNotContains($matched->id, array_map(fn ($other) => $other->id, $others));
    }

    public function test_random_call_with_a_matched_profile_key_may_target_a_free_host(): void
    {
        $boy = $this->boy();
        $free = $this->girl(false);
        $this->girl();

        $this->actingAs($boy)->postJson('/api/v1/calls', [
            'type' => 'audio', 'random' => true, 'profile_key' => $this->profileKey($free), 'idempotency_key' => 'call-key-000001',
        ])->assertCreated()
            ->assertJsonPath('data.call.mode', 'random')
            ->assertJsonPath('data.call.peer.id', $free->id)
            ->assertJsonPath('data.call.is_billable', false)
            ->assertJsonPath('data.call.billing', null);
    }

    public function test_random_call_to_a_matched_host_that_is_no_longer_available_returns_the_shuffle_conflict(): void
    {
        $boy = $this->boy(500);
        $busyHost = $this->girl();
        $this->actingAs($this->boy(500))->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $busyHost->id, 'idempotency_key' => 'other-key-000001'])->assertCreated();
        $blockedByHost = $this->girl();
        $this->block($blockedByHost, $boy);
        $blockedByMember = $this->girl();
        $this->block($boy, $blockedByMember);

        $this->assertMatchedHostsAreUnavailable($boy, [
            'offline' => $this->girl(true, ['presence_status' => 'offline']),
            'video disabled' => $this->girl(true, ['video_call_enabled' => false]),
            'busy' => $busyHost,
            'blocked by host' => $blockedByHost,
            'blocked by member' => $blockedByMember,
            'no active plan' => $this->girl(true, ['host_call_plan_id' => null]),
        ]);
        $this->assertSame(1, CallSession::query()->count(), 'Only the setup call by the other member exists.');
    }

    public function test_random_call_to_a_matched_host_that_is_ineligible_or_gone_returns_the_shuffle_conflict(): void
    {
        $boy = $this->boy(500);
        $gone = $this->girl();
        $goneKey = $this->profileKey($gone);
        // Acceptance records restrict deleting their member (the app never deletes members); clear them for this simulation.
        DB::table('user_agreement_acceptances')->where('user_id', $gone->id)->delete();
        $gone->delete();

        $this->assertMatchedHostsAreUnavailable($boy, [
            'unverified' => $this->girl(true, ['is_verified' => false]),
            'no photo' => $this->girl(true, ['profile_image_path' => null]),
            'suspended' => $this->girl(true, ['status' => 'suspended']),
            'not a host' => $this->boy(),
        ]);

        $this->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'profile_key' => $goneKey, 'idempotency_key' => 'call-key-000099'])
            ->assertConflict()->assertJsonPath('message', 'This member is no longer available. Shuffle again to find someone else.');
        $this->assertSame(0, CallSession::query()->count());
    }

    /** @param array<string,User> $hosts */
    private function assertMatchedHostsAreUnavailable(User $caller, array $hosts): void
    {
        $this->actingAs($caller);

        $index = 0;
        foreach ($hosts as $label => $host) {
            $index++;
            $this->postJson('/api/v1/calls', [
                'type' => 'video', 'random' => true, 'profile_key' => $this->profileKey($host), 'idempotency_key' => 'call-key-0000'.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
            ])->assertConflict()->assertJsonPath('message', 'This member is no longer available. Shuffle again to find someone else.', $label);
        }
    }

    public function test_random_call_to_a_matched_host_with_the_wrong_call_type_enabled_only_depends_on_the_requested_type(): void
    {
        $boy = $this->boy(500);
        $audioOnly = $this->girl(true, ['video_call_enabled' => false]);
        $key = $this->profileKey($audioOnly);

        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'profile_key' => $key, 'idempotency_key' => 'call-key-000001'])->assertConflict();
        $this->postJson('/api/v1/calls', ['type' => 'audio', 'random' => true, 'profile_key' => $key, 'idempotency_key' => 'call-key-000002'])
            ->assertCreated()->assertJsonPath('data.call.peer.id', $audioOnly->id);
    }

    public function test_random_call_to_a_matched_host_needs_one_minute_of_balance(): void
    {
        $girl = $this->girl();
        $key = $this->profileKey($girl);
        $poor = $this->boy(25);

        $this->actingAs($poor)->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'profile_key' => $key, 'idempotency_key' => 'call-key-000001'])
            ->assertUnprocessable()
            ->assertJsonPath('required_coins', 40)->assertJsonPath('balance', 25)
            ->assertJsonValidationErrors('coins');
        $this->assertSame(0, CallSession::query()->count());

        $this->postJson('/api/v1/calls', ['type' => 'audio', 'random' => true, 'profile_key' => $key, 'idempotency_key' => 'call-key-000002'])
            ->assertCreated()->assertJsonPath('data.call.peer.id', $girl->id);
    }

    public function test_random_call_with_an_invalid_profile_key_is_the_generic_not_found_used_for_direct_calls(): void
    {
        $boy = $this->boy(500);
        $this->girl();
        $this->actingAs($boy);

        foreach (['AAAA-garbage_key', 'not valid!'] as $index => $key) {
            $this->postJson('/api/v1/calls', ['type' => 'audio', 'random' => true, 'profile_key' => $key, 'idempotency_key' => 'call-key-00000'.$index])
                ->assertNotFound()->assertJsonPath('message', 'This member is not available for calls.');
        }
        $this->assertSame(0, CallSession::query()->count());
    }

    public function test_random_call_with_a_matched_profile_key_keeps_the_caller_and_request_rules(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $otherGirl = $this->girl();

        // A host cannot place calls, and random never accepts a raw callee_id alongside a key.
        $this->actingAs($girl)->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'profile_key' => $this->profileKey($otherGirl), 'idempotency_key' => 'call-key-000001'])->assertForbidden();
        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'profile_key' => $this->profileKey($girl), 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000002'])
            ->assertUnprocessable()->assertJsonValidationErrors('random');
        $this->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000003'])
            ->assertUnprocessable()->assertJsonValidationErrors('random');
        $this->assertSame(0, CallSession::query()->count());

        // A caller already in a call keeps the specific busy answer.
        $this->startVideoCall($boy, $girl, 'call-key-000004');
        $this->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'profile_key' => $this->profileKey($otherGirl), 'idempotency_key' => 'call-key-000005'])
            ->assertConflict()->assertJsonPath('message', 'You are already in a call.');
    }

    public function test_random_call_with_a_matched_profile_key_is_idempotent(): void
    {
        $boy = $this->boy(500);
        $matched = $this->girl();
        $payload = ['type' => 'video', 'random' => true, 'profile_key' => $this->profileKey($matched), 'idempotency_key' => 'call-key-000001'];

        $first = $this->actingAs($boy)->postJson('/api/v1/calls', $payload)->assertCreated();
        $replay = $this->postJson('/api/v1/calls', $payload)->assertOk();

        $this->assertSame($first->json('data.call.id'), $replay->json('data.call.id'));
        $this->assertSame('random', $replay->json('data.call.mode'));
        $this->assertSame(1, CallSession::query()->count());

        // Mode is part of the key's identity: a direct request cannot reuse a random call's key, nor the reverse.
        $this->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $matched->id, 'idempotency_key' => 'call-key-000001'])
            ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        $direct = $this->startVideoCall($this->boy(500), $this->girl(), 'call-key-000001');
        $this->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'profile_key' => $this->profileKey($this->girl()), 'idempotency_key' => 'call-key-000001'])
            ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        $this->assertSame('direct', $direct['call']['mode']);
    }

    /** A girl who owns a ring-capable Android phone (the ring-device rule is on in these cases). */
    private function girlWithRingDevice(): User
    {
        config(['agora.require_ring_device' => true]);
        $girl = $this->girl();
        $token = $girl->createToken('app')->accessToken;
        PushDevice::query()->create([
            'user_id' => $girl->id, 'personal_access_token_id' => $token->id, 'fid' => 'fid_ring_'.$girl->id.'_AAAAAAAAAAAA',
            'platform' => 'android', 'last_seen_at' => now(),
        ]);

        return $girl;
    }

    public function test_ring_device_rule_on_create_refuses_a_girl_with_no_phone_with_the_host_offline_message(): void
    {
        config(['agora.require_ring_device' => true]);
        $girl = $this->girl();

        $this->actingAs($this->boy(200))->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'ring-api-000001'])
            ->assertStatus(409)->assertJsonPath('message', 'This host is offline right now.')->assertJsonMissingPath('code');
        $this->assertSame(0, CallSession::query()->count());
    }

    public function test_ring_device_rule_on_accept_still_works_after_the_device_row_is_deleted_mid_ring(): void
    {
        $girl = $this->girlWithRingDevice();
        $callId = $this->startVideoCall($this->boy(200), $girl, 'ring-api-000002')['call']['id'];

        PushDevice::query()->where('user_id', $girl->id)->delete();

        $this->actingAs($girl)->postJson("/api/v1/calls/{$callId}/accept")->assertOk();
        $this->assertSame(CallSession::STATUS_ONGOING, CallSession::query()->findOrFail($callId)->status);
    }

    public function test_ring_device_rule_on_two_boys_calling_one_girl_make_one_call_and_host_busy(): void
    {
        $girl = $this->girlWithRingDevice();
        $first = $this->boy(200);
        $second = $this->boy(200);

        $this->actingAs($first)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'ring-api-000003'])->assertCreated();
        $this->actingAs($second)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'ring-api-000004'])
            ->assertConflict()->assertJsonPath('message', __('errors.calls.host_busy'));
        $this->assertSame(1, CallSession::query()->count());
    }
}
