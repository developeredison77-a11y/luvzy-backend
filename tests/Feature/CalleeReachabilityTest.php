<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendCallPush;
use App\Models\AdminUser;
use App\Models\CallSession;
use App\Models\PushDevice;
use App\Models\User;
use App\Services\Admin\UserPresenceService;
use App\Services\Auth\LiveMemberSessions;
use App\Services\Calls\CalleeReachability;
use App\Services\Calls\CallPushMessages;
use App\Services\Calls\CallService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/**
 * Server-side presence for calls: a boy can ring a girl while she is switched online on an active, verified account.
 * A token or push device alone never makes her online; a session or recent activity is not required. Three missed
 * calls in a row (MissedCallPresenceGuard) switch her offline.
 */
final class CalleeReachabilityTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
        // Web sessions live in the database in production, so a signed-out girl has no session row either.
        config(['session.driver' => 'database']);
    }

    /** A girl with a live API token (a signed-in phone), recently active unless told otherwise. */
    private function signedInGirl(array $attributes = []): User
    {
        $girl = $this->girl(true, $attributes);
        $girl->createToken('app');

        return $girl;
    }

    private function pushDevice(User $user, ?\DateTimeInterface $seen = null): PushDevice
    {
        $token = $user->tokens()->first() ?? $user->createToken('app')->accessToken;

        return PushDevice::query()->create([
            'user_id' => $user->id, 'personal_access_token_id' => $token->id, 'fid' => 'fid_'.str_pad((string) ++$this->sequence, 22, 'A'),
            'platform' => 'android', 'last_seen_at' => $seen ?? now(),
        ]);
    }

    private function ring(User $boy, User $girl, string $key = 'reach-key-000001')
    {
        return $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => $key]);
    }

    public function test_only_a_web_guard_member_session_counts_not_an_admin_session_sharing_the_id(): void
    {
        $girl = $this->girl(true);
        $insert = fn (string $id, string $key) => DB::table('sessions')->insert([
            'id' => $id, 'user_id' => $girl->id, 'ip_address' => '127.0.0.1', 'user_agent' => 't',
            'payload' => base64_encode(serialize([$key => $girl->id])), 'last_activity' => time(),
        ]);
        $reachability = app(CalleeReachability::class);

        $insert('admin-session', Auth::guard('admin')->getName());
        $this->assertFalse($reachability->hasLiveSession($girl));

        $insert('member-session', Auth::guard('web')->getName());
        app()->forgetInstance(LiveMemberSessions::class); // a new request: the per-request memo starts empty
        $this->assertTrue($reachability->hasLiveSession($girl));
    }

    public function test_a_live_api_token_is_a_live_session_but_an_expired_one_is_not(): void
    {
        $girl = $this->girl(true);
        $reachability = app(CalleeReachability::class);
        $this->assertFalse($reachability->hasLiveSession($girl));

        $token = $girl->createToken('app')->accessToken;
        $this->assertTrue($reachability->hasLiveSession($girl));

        $token->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->assertFalse($reachability->hasLiveSession($girl));
    }

    public function test_the_live_session_table_is_scanned_once_per_request_and_not_kept_for_the_next(): void
    {
        $girl = $this->girl(true);
        DB::table('sessions')->insert([
            'id' => 'member-session', 'user_id' => $girl->id, 'ip_address' => '127.0.0.1', 'user_agent' => 't',
            'payload' => base64_encode(serialize([Auth::guard('web')->getName() => $girl->id])), 'last_activity' => time(),
        ]);
        $reachability = app(CalleeReachability::class);
        $sessionQueries = 0;
        DB::listen(function ($query) use (&$sessionQueries): void {
            if (str_contains($query->sql, 'from `sessions`') || str_contains($query->sql, 'from "sessions"')) {
                $sessionQueries++;
            }
        });

        $this->assertTrue($reachability->hasLiveSession($girl));
        $this->assertTrue($reachability->hasLiveSession($girl));
        $this->assertSame(1, $sessionQueries);

        // A new request (or queue job) gets a fresh scan.
        app()->forgetInstance(LiveMemberSessions::class);
        $reachability->hasLiveSession($girl);
        $this->assertSame(2, $sessionQueries);
    }

    public function test_is_present_is_the_presence_only_rule_even_with_the_ring_device_rule_on(): void
    {
        config(['agora.require_ring_device' => true]);
        $girl = $this->girl(true);
        $reachability = app(CalleeReachability::class);

        $this->assertTrue($reachability->isPresent($girl));
        $this->assertFalse($reachability->isReachable($girl));

        $girl->forceFill(['presence_status' => 'offline'])->save();
        $this->assertFalse($reachability->isPresent($girl));
    }

    public function test_a_signed_in_online_and_active_girl_can_be_called(): void
    {
        $this->ring($this->boy(500), $this->signedInGirl())->assertCreated();
    }

    public function test_an_offline_girl_is_refused_even_with_a_token_and_a_push_device(): void
    {
        $girl = $this->signedInGirl(['presence_status' => 'offline']);
        $this->pushDevice($girl);

        $this->ring($this->boy(500), $girl)->assertStatus(409)->assertJsonPath('message', 'This host is offline right now.');
        $this->assertSame(0, CallSession::query()->count());
    }

    public function test_a_switched_online_girl_with_no_session_and_old_activity_can_be_called(): void
    {
        $girl = $this->girl(true, ['last_seen_at' => now()->subDays(30)]);
        $this->assertSame(0, $girl->tokens()->count());

        $this->ring($this->boy(500), $girl)->assertCreated();
    }

    public function test_a_suspended_or_unverified_girl_cannot_be_called(): void
    {
        $boy = $this->boy(500);

        $this->ring($boy, $this->signedInGirl(['status' => 'suspended']), 'reach-key-000002')->assertStatus(404);
        $this->ring($boy, $this->signedInGirl(['is_verified' => false]), 'reach-key-000003')->assertStatus(404);
        $this->assertSame(0, CallSession::query()->count());
    }

    public function test_a_girl_who_never_registered_activity_can_be_called(): void
    {
        $this->ring($this->boy(500), $this->girl(true, ['last_seen_at' => null]))->assertCreated();
    }

    public function test_random_calls_match_an_online_girl_without_a_session_and_skip_an_offline_one(): void
    {
        $offline = $this->girl(true, ['presence_status' => 'offline']);
        $boy = $this->boy(500);

        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'idempotency_key' => 'reach-key-000009'])
            ->assertStatus(409);

        $online = $this->girl(true, ['last_seen_at' => now()->subDays(3)]);
        $callId = $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'random' => true, 'idempotency_key' => 'reach-key-000010'])
            ->assertCreated()->json('data.call.id');
        $this->assertSame($online->id, (int) CallSession::query()->findOrFail($callId)->callee_id);
        $this->assertNotSame($offline->id, (int) CallSession::query()->findOrFail($callId)->callee_id);
    }

    public function test_going_offline_while_it_rings_closes_the_call_and_sends_the_cancel_push(): void
    {
        config(['services.fcm.enabled' => true]);
        Queue::fake();
        $girl = $this->signedInGirl();
        $boy = $this->boy(500);
        $callId = $this->ring($boy, $girl)->assertCreated()->json('data.call.id');

        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => false])->assertOk();

        $call = CallSession::query()->findOrFail($callId);
        $this->assertSame(CallSession::STATUS_FAILED, $call->status);
        $this->assertSame('ineligible', $call->end_reason);
        $this->assertSame(0, (int) $call->billed_minutes);
        Queue::assertPushed(SendCallPush::class, fn (SendCallPush $job): bool => $job->callId === $callId && $job->kind === SendCallPush::KIND_CANCEL);
        $this->assertNull(app(CallService::class)->incoming($girl));
        // The caller's own view shows the ended call.
        $this->actingAs($boy)->getJson("/api/v1/calls/{$callId}")->assertOk()->assertJsonPath('data.call.status', 'failed');
    }

    public function test_the_admin_setting_a_girl_offline_closes_her_ringing_call(): void
    {
        $girl = $this->signedInGirl();
        $callId = $this->ring($this->boy(500), $girl)->assertCreated()->json('data.call.id');

        $admin = AdminUser::query()->create(['name' => 'Ops', 'email' => 'ops@example.test', 'password' => bcrypt('secret-secret-1')]);
        app(UserPresenceService::class)->update(request(), $admin, $girl, 'offline', 'Support request from host');

        $this->assertSame(CallSession::STATUS_FAILED, CallSession::query()->findOrFail($callId)->status);
    }

    public function test_logging_out_with_no_other_live_session_closes_her_ringing_call(): void
    {
        $girl = $this->girl();
        $plain = $girl->createToken('app')->plainTextToken;
        $callId = $this->ring($this->boy(500), $girl)->assertCreated()->json('data.call.id');

        Auth::forgetGuards();
        $this->withToken($plain)->postJson('/api/v1/auth/logout')->assertOk();

        $this->assertSame(CallSession::STATUS_FAILED, CallSession::query()->findOrFail($callId)->status);
    }

    public function test_logging_out_while_another_session_is_live_keeps_her_ringing_call(): void
    {
        $girl = $this->girl();
        $plain = $girl->createToken('phone')->plainTextToken;
        $girl->createToken('tablet'); // her other device stays signed in
        $callId = $this->ring($this->boy(500), $girl)->assertCreated()->json('data.call.id');

        Auth::forgetGuards();
        $this->withToken($plain)->postJson('/api/v1/auth/logout')->assertOk();

        $this->assertSame(CallSession::STATUS_RINGING, CallSession::query()->findOrFail($callId)->status);
    }

    public function test_accept_is_refused_when_she_is_no_longer_reachable(): void
    {
        $girl = $this->signedInGirl();
        $callId = $this->ring($this->boy(500), $girl)->assertCreated()->json('data.call.id');
        // She flipped offline without the ring being closed (a race): accepting must not connect the call.
        $girl->forceFill(['presence_status' => 'offline'])->save();

        $this->actingAs($girl)->postJson("/api/v1/calls/{$callId}/accept")->assertStatus(409)->assertJsonPath('message', 'This host is offline right now.');

        $call = CallSession::query()->findOrFail($callId);
        $this->assertSame(CallSession::STATUS_FAILED, $call->status);
        $this->assertNull($call->answered_at);
        $this->assertSame(0, (int) $call->billed_minutes);
    }

    public function test_the_incoming_push_is_skipped_once_the_call_is_not_ringing_and_its_ttl_is_the_remaining_ring(): void
    {
        $girl = $this->signedInGirl();
        $callId = $this->ring($this->boy(500), $girl)->assertCreated()->json('data.call.id');
        $call = CallSession::query()->with('caller')->findOrFail($callId);
        $messages = app(CallPushMessages::class);

        $this->travel(20)->seconds();
        $payload = $messages->incoming($call, $girl, $messages->remainingRingSeconds($call));
        $this->assertSame('25s', $payload['android']['ttl']);

        $call->forceFill(['status' => CallSession::STATUS_FAILED])->save();
        $this->assertSame(0, $messages->remainingRingSeconds($call->fresh()));
    }

    public function test_listings_and_the_online_flag_use_the_same_rule(): void
    {
        $boy = $this->boy(500);
        $reachable = $this->girl(true, ['last_seen_at' => now()->subDays(3)]); // no token, old activity: still online
        $offline = $this->girl(true, ['presence_status' => 'offline']);
        $suspended = $this->girl(true, ['status' => 'suspended']);
        $unverified = $this->girl(true, ['is_verified' => false]);

        $ids = array_keys(app(CalleeReachability::class)->reachableIds([$reachable, $offline, $suspended, $unverified]));
        $this->assertSame([$reachable->id], $ids);

        $online = collect($this->actingAs($boy)->getJson('/api/v1/home/explore?online_only=1')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains($reachable->id, $online);
        $this->assertNotContains($offline->id, $online);
        $this->assertNotContains($suspended->id, $online);
        $this->assertNotContains($unverified->id, $online);

        $flags = collect($this->actingAs($boy)->getJson('/api/v1/home/explore')->assertOk()->json('data'))->pluck('online', 'id');
        $this->assertTrue($flags[$reachable->id]);
        $this->assertFalse($flags[$offline->id] ?? false);
    }
}
