<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallGift;
use App\Models\CallGiftRequest;
use App\Models\CallSession;
use App\Models\ChatConversation;
use App\Models\PushDevice;
use App\Models\UserAgreementAcceptance;
use App\Services\Calls\CalleeReachability;
use App\Services\Calls\RingDevicePresence;
use App\Services\Notifications\HostPresenceAlerts;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/**
 * Host Terms re-acceptance end to end: who is locked, what a locked host can still do (earnings, notifications, safety),
 * that no new interaction reaches her (list, call, chat, gift) while her presence flag still says online, and that
 * accepting restores everything with no other change.
 */
final class HostTermsReacceptanceTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private const VERSION = '2026-12-22';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
        RateLimiter::clear('host-terms-accept');
    }

    public function test_new_host_old_version_and_current_version_hosts_are_locked_or_open_as_expected(): void
    {
        $new = $this->girl();
        DB::table('user_agreement_acceptances')->where('user_id', $new->id)->delete();
        $old = $this->girl();
        DB::table('user_agreement_acceptances')->where('user_id', $old->id)->delete();
        UserFactory::recordHostTermsAcceptance($old, '2026-11-24');
        $current = $this->girl();

        $this->actingAs($new)->getJson('/api/v1/home')->assertForbidden()->assertJsonPath('code', 'host_terms_required');
        $this->actingAs($old)->getJson('/api/v1/home')->assertForbidden()->assertJsonPath('code', 'host_terms_required');
        $this->actingAs($current)->getJson('/api/v1/home')->assertOk();
        $this->actingAs($this->boy(10))->getJson('/api/v1/home')->assertOk();
    }

    public function test_accepting_keeps_the_old_version_row_and_repeating_it_adds_nothing(): void
    {
        $girl = $this->girl();
        DB::table('user_agreement_acceptances')->where('user_id', $girl->id)->delete();
        $oldRow = UserFactory::recordHostTermsAcceptance($girl, '2026-11-24');
        $before = $oldRow->fresh()->only(['id', 'version', 'accepted_at', 'document_sha256', 'ip_address']);

        $this->actingAs($girl);
        $this->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])->assertOk();
        $this->postJson('/api/mobile/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])->assertOk();
        $this->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])->assertOk();

        $rows = UserAgreementAcceptance::query()->where('user_id', $girl->id)->orderBy('id')->get();
        $this->assertSame(['2026-11-24', self::VERSION], $rows->pluck('version')->all());
        $this->assertEquals($before, $rows->first()->only(['id', 'version', 'accepted_at', 'document_sha256', 'ip_address']));
        $this->assertSame($girl->id, $rows->last()->user_id);
        $this->assertNotNull($rows->last()->accepted_at);
    }

    public function test_a_locked_host_keeps_notifications_and_safety_but_nothing_that_exposes_her(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $girl = $this->girl();
        DB::table('user_agreement_acceptances')->where('user_id', $girl->id)->delete();
        $boy = $this->boy(10);
        $this->actingAs($girl);

        foreach (['/api/v1', '/api/mobile/v1'] as $base) {
            $this->getJson("$base/notifications")->assertOk();
            $this->patchJson("$base/notifications/read-all")->assertOk();
            $this->assertNotLocked($this->patchJson("$base/notifications/999999/read"));
            $this->assertNotLocked($this->postJson("$base/notifications/999999/engagement", []));
            $this->getJson("$base/notification-preferences")->assertOk();
            $this->assertNotLocked($this->patchJson("$base/notification-preferences", []));
            $this->getJson("$base/safety/blocked")->assertOk();
            $this->assertNotLocked($this->postJson("$base/safety/blocked", ['user_id' => $boy->id]));
            $this->assertNotLocked($this->deleteJson("$base/safety/blocked/{$boy->id}"));
            $this->assertNotLocked($this->postJson("$base/safety/reports", []));
        }

        $conversation = ChatConversation::query()->create(['boy_user_id' => $boy->id, 'girl_user_id' => $girl->id]);
        $gated = [
            ['getJson', '/api/v1/home'],
            ['getJson', '/api/v1/referrals'],
            ['getJson', '/api/v1/home/stories'],
            ['getJson', '/api/mobile/v1/home/favorites'],
            ['patchJson', '/api/v1/home/presence', ['online' => true]],
            ['patchJson', '/api/mobile/v1/home/presence', ['online' => true]],
            ['patchJson', '/api/v1/home/profile', ['city' => 'Pune']],
            ['postJson', '/api/v1/chat/conversations/'.$conversation->id.'/messages', ['body' => 'hi']],
            ['postJson', '/api/v1/calls', ['type' => 'video', 'callee_id' => $boy->id, 'idempotency_key' => 'call-key-locked-1']],
            ['putJson', '/api/v1/host/plans/selection', []],
        ];
        foreach ($gated as $entry) {
            [$method, $path, $payload] = array_pad($entry, 3, []);
            $this->{$method}($path, $payload)->assertForbidden()->assertJsonPath('code', 'host_terms_required');
        }
        $this->assertSame(0, $conversation->messages()->count());
    }

    public function test_a_locked_host_still_marked_online_is_not_listed_called_messaged_or_gifted_until_she_accepts(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $boy = $this->boy(1000);
        $girl = $this->girl(true, ['name' => 'Locked Lila']);
        $conversation = (int) $this->actingAs($boy)->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])->assertOk()->json('data.id');
        $call = $this->answeredCall($boy, $girl);
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/gift-requests", ['gift_id' => $this->giftFor(100)->id])->assertSuccessful();
        $this->travel(2)->seconds();
        $pending = CallGiftRequest::query()->sole();
        $coins = $this->coinBalance($boy);

        // A new Host Terms version: her acceptance of the current one is gone; her presence flag is untouched.
        DB::table('user_agreement_acceptances')->where('user_id', $girl->id)->delete();
        $this->assertSame('online', $girl->fresh()->presence_status);

        // Lists: absent.
        $this->actingAs($boy);
        foreach (['/api/v1/home/active-profiles', '/api/v1/home/random-call-profiles?mode=video', '/api/v1/home/explore?online_only=1&per_page=24'] as $path) {
            $names = collect($this->getJson($path)->assertOk()->json('data'))->pluck('name')->all();
            $this->assertNotContains('Locked Lila', $names, $path);
        }
        // Chat: no new message.
        $this->actingAs($boy)->postJson("/api/v1/chat/conversations/{$conversation}/messages", ['body' => 'Hello', 'idempotency_key' => 'reaccept-key-0000001'])->assertForbidden();
        // The ongoing call is never cut by the lock.
        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertOk()->assertJsonPath('data.call.status', 'ongoing');
        // Gifts: a direct send and the accept of her earlier request both refuse; nothing moves; the call stays ongoing.
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gifts", ['gift_id' => $this->giftFor(100)->id, 'idempotency_key' => 'gift-key-0000001'])
            ->assertStatus(409);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$pending->id}/accept", ['idempotency_key' => 'gift-key-0000002'])
            ->assertStatus(409);
        // She cannot ask for a new one either (her own 403 body).
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/gift-requests", ['gift_id' => $this->giftFor(50)->id])
            ->assertForbidden()->assertJsonPath('code', 'host_terms_required');
        $this->assertSame(0, CallGift::query()->count());
        $this->assertSame($coins, $this->coinBalance($boy));
        $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status);
        $this->assertSame(CallGiftRequest::STATUS_PENDING, $pending->fresh()->status);

        // A second boy cannot start a call to her.
        $other = $this->boy(500);
        $this->actingAs($other)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000002'])->assertStatus(409);

        // She accepts: visible and reachable again, with no other change to her.
        $this->actingAs($girl)->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])->assertOk();
        $this->actingAs($boy);
        foreach (['/api/v1/home/active-profiles', '/api/v1/home/explore?online_only=1&per_page=24'] as $path) {
            $names = collect($this->getJson($path)->assertOk()->json('data'))->pluck('name')->all();
            $this->assertContains('Locked Lila', $names, $path);
        }
        $this->actingAs($boy)->postJson("/api/v1/chat/conversations/{$conversation}/messages", ['body' => 'Hello', 'idempotency_key' => 'reaccept-key-0000002'])->assertSuccessful();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gifts", ['gift_id' => $this->giftFor(100)->id, 'idempotency_key' => 'gift-key-0000003'])->assertOk();
        $this->assertSame(1, CallGift::query()->count());
        $this->assertSame('online', $girl->fresh()->presence_status);
    }

    public function test_an_ongoing_call_survives_a_terms_bump_for_the_host_and_a_new_call_does_not(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        DB::table('user_agreement_acceptances')->where('user_id', $girl->id)->delete();

        $this->actingAs($girl)->getJson("/api/v1/calls/{$call->id}")->assertOk()->assertJsonPath('data.call.status', 'ongoing');
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()->assertJsonPath('data.call.status', 'ongoing');
        $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status);
        $this->assertNotNull($call->fresh()->callee_last_seen_at);

        // She cannot start a call or ask for a gift.
        $this->actingAs($girl)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $boy->id, 'idempotency_key' => 'call-key-000010'])
            ->assertForbidden()->assertJsonPath('code', 'host_terms_required');
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/gift-requests", ['gift_id' => $this->giftFor(50)->id])
            ->assertForbidden()->assertJsonPath('code', 'host_terms_required');

        // She can still hang up: the call ends normally and is billed through the usual path.
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/end", ['reason' => 'hangup'])->assertOk()->assertJsonPath('data.call.status', 'ended');
        $this->assertSame(CallSession::STATUS_ENDED, $call->fresh()->status);
    }

    public function test_a_locked_host_gets_no_gift_request_option_on_her_ongoing_call_and_it_returns_after_she_accepts(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->giftFor(100);
        $show = fn ($as) => $this->actingAs($as)->getJson("/api/v1/calls/{$call->id}")->assertOk()->json('data.call.gift_options');

        $this->assertTrue($show($girl)['can_request']);
        $boyBefore = $show($boy);

        DB::table('user_agreement_acceptances')->where('user_id', $girl->id)->delete();
        $this->assertFalse($show($girl)['can_request']);
        $this->assertSame($boyBefore, $show($boy));

        $this->actingAs($girl)->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])->assertOk();
        $this->assertTrue($show($girl)['can_request']);
    }

    public function test_a_locked_host_cannot_accept_a_call_that_was_ringing_when_the_version_changed(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];
        DB::table('user_agreement_acceptances')->where('user_id', $girl->id)->delete();

        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/accept")->assertForbidden()->assertJsonPath('code', 'host_terms_required');
        $this->assertSame(CallSession::STATUS_RINGING, CallSession::query()->findOrFail($id)->status);
    }

    public function test_a_locked_host_can_renew_the_token_of_an_ongoing_call_so_it_is_not_dropped(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->assertTrue($call->is_billable);
        DB::table('user_agreement_acceptances')->where('user_id', $girl->id)->delete();

        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/token")->assertOk()->assertJsonStructure(['data' => ['rtc']]);
        $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status);
    }

    public function test_a_locked_host_cannot_get_a_token_for_a_call_that_is_not_ongoing(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];
        DB::table('user_agreement_acceptances')->where('user_id', $girl->id)->delete();

        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/token")->assertForbidden()->assertJsonPath('code', 'host_terms_required');
        $this->assertSame(CallSession::STATUS_RINGING, CallSession::query()->findOrFail($id)->status);

        // The same host, accepted again, gets the usual answer for a ringing call she is the callee of.
        UserFactory::recordHostTermsAcceptance($girl, self::VERSION);
        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/token")->assertStatus(409);
    }

    public function test_the_locked_host_token_refusal_has_the_same_body_as_the_middleware_lock_on_both_prefixes(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];
        DB::table('user_agreement_acceptances')->where('user_id', $girl->id)->delete();

        $lock = $this->actingAs($girl)->getJson('/api/v1/home')->assertForbidden();
        foreach (['/api/v1', '/api/mobile/v1'] as $base) {
            $this->app['auth']->forgetGuards();
            $this->actingAs($girl);
            $r = $this->postJson("{$base}/calls/{$id}/token")->assertForbidden();
            // The action-toast decorator may add a `toast` key to controller errors; message and code are the contract.
            $this->assertSame(Arr::only($lock->json(), ['message', 'code']), Arr::only($r->json(), ['message', 'code']), "body differs on {$base}");
            $this->assertSame('host_terms_required', $r->json('code'));
        }
        $this->assertSame(CallSession::STATUS_RINGING, CallSession::query()->findOrFail($id)->status);
    }

    public function test_token_renewal_for_the_caller_boy_and_an_accepted_host_is_unchanged(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/token")->assertOk()->assertJsonStructure(['data' => ['rtc']]);
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/token")->assertOk()->assertJsonStructure(['data' => ['rtc']]);
    }

    public function test_the_ring_device_sweep_leaves_a_locked_host_online_and_still_sets_an_unlocked_one_without_a_phone_offline(): void
    {
        config(['agora.require_ring_device' => true, 'agora.ring_device_fresh_days' => 30]);
        $locked = $this->girl();
        $unlocked = $this->girl();
        $token = $locked->createToken('app')->accessToken;
        PushDevice::query()->create([
            'user_id' => $locked->id, 'personal_access_token_id' => $token->id, 'fid' => str_pad('fid_locked', 22, 'A'),
            'platform' => 'android', 'last_seen_at' => now(),
        ]);
        DB::table('user_agreement_acceptances')->where('user_id', $locked->id)->delete();

        $this->assertSame(1, app(RingDevicePresence::class)->sweep());

        $this->assertSame('online', $locked->fresh()->presence_status);
        $this->assertSame('offline', $unlocked->fresh()->presence_status);
    }

    public function test_a_locked_host_is_not_reachable_and_no_host_online_push_announces_her(): void
    {
        $girl = $this->girl();
        $reachability = app(CalleeReachability::class);
        $this->assertTrue($reachability->isReachable($girl));
        $this->assertArrayHasKey($girl->id, $reachability->reachableIds([$girl]));

        DB::table('user_agreement_acceptances')->where('user_id', $girl->id)->delete();
        $this->assertFalse($reachability->isReachable($girl));
        $this->assertSame([], $reachability->reachableIds([$girl]));
        $this->assertSame(HostPresenceAlerts::NOT_ONLINE, app(HostPresenceAlerts::class)->queueOnlineBroadcast($girl->id));
        // Presence-only (answering a call that is already ringing) is not widened or narrowed by the lock.
        $this->assertTrue($reachability->isPresent($girl));
    }

    public function test_likes_interests_and_follows_to_a_locked_host_are_refused_but_undoing_one_still_works(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $boy = $this->boy(100);
        $girl = $this->girl();
        $key = $this->profileKey($girl);
        $this->actingAs($boy);
        $this->putJson("/api/v1/home/active-profiles/{$key}/like", ['active' => true])->assertOk();
        $this->putJson("/api/v1/home/active-profiles/{$key}/interest", ['active' => true])->assertOk();
        $this->putJson("/api/v1/home/interactions/{$girl->id}", ['type' => 'follow', 'active' => true])->assertOk();

        DB::table('user_agreement_acceptances')->where('user_id', $girl->id)->delete();

        $this->putJson("/api/v1/home/interactions/{$girl->id}", ['type' => 'follow', 'active' => false])->assertOk();
        $this->putJson("/api/v1/home/interactions/{$girl->id}", ['type' => 'like', 'active' => true])->assertNotFound();
        $this->putJson("/api/v1/home/interactions/{$girl->id}", ['type' => 'follow', 'active' => true])->assertNotFound();
        $this->putJson("/api/v1/home/interactions/{$girl->id}", ['type' => 'interest', 'active' => true])->assertNotFound();
        $this->putJson("/api/v1/home/active-profiles/{$key}/interest", ['active' => false])->assertOk();
        $this->putJson("/api/v1/home/active-profiles/{$key}/like", ['active' => false])->assertOk();
        $this->assertSame(0, DB::table('user_interactions')->where('user_id', $boy->id)->where('target_user_id', $girl->id)->whereIn('type', ['like', 'follow'])->count());

        $this->putJson("/api/v1/home/active-profiles/{$key}/like", ['active' => true])->assertNotFound();
        $this->putJson("/api/v1/home/active-profiles/{$key}/interest", ['active' => true])->assertNotFound();
        $this->assertSame(0, DB::table('user_interactions')->where('user_id', $boy->id)->where('target_user_id', $girl->id)->count());
        $this->assertSame(0, DB::table('interests')->where('user_id', $boy->id)->where('target_user_id', $girl->id)->count());

        // Accepting restores them.
        $this->actingAs($girl)->postJson('/api/v1/host-terms/acceptance', ['version' => self::VERSION, 'accepted' => true])->assertOk();
        $this->actingAs($boy)->putJson("/api/v1/home/active-profiles/{$key}/like", ['active' => true])->assertOk();
    }

    public function test_a_locked_host_can_load_other_members_avatars_but_a_waiting_member_still_cannot(): void
    {
        $this->actAsAppClient = false; // avatars are loaded by a website session
        $this->withoutMiddleware(ThrottleRequests::class);
        Storage::fake('local');
        Storage::disk('local')->put('profiles/boy.jpg', 'jpeg-bytes');
        $boy = $this->boy(10, ['profile_image_path' => 'profiles/boy.jpg']);
        $locked = $this->girl();
        DB::table('user_agreement_acceptances')->where('user_id', $locked->id)->delete();
        $waiting = $this->girl(true, ['is_verified' => false]);
        $blocker = $this->boy(10, ['profile_image_path' => 'profiles/boy.jpg']);

        foreach (['/api/v1', '/api/mobile/v1'] as $base) {
            $this->actingAs($locked)->get("$base/home/profiles/{$boy->id}/photo")->assertOk();
            $this->actingAs($waiting)->getJson("$base/home/profiles/{$boy->id}/photo")->assertForbidden()->assertJsonPath('code', 'verification_pending');
        }
        // The controller's own rules still apply: a blocked member's photo stays hidden from her.
        $this->block($blocker, $locked);
        $this->actingAs($locked)->get("/api/v1/home/profiles/{$blocker->id}/photo")->assertNotFound();
    }

    private function assertNotLocked($response): void
    {
        $this->assertNotSame('host_terms_required', $response->json('code'), (string) $response->getContent());
        $this->assertNotSame(403, $response->status(), (string) $response->getContent());
    }
}
