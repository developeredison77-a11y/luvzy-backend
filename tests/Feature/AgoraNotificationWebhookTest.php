<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Jobs\BanCallChannel;
use App\Models\CallSession;
use App\Models\WalletLedgerEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/**
 * Signed Agora NCS webhook. Seeded economics (see CallFixtures): one video minute = 40 coins / 240 paise to the host.
 */
final class AgoraNotificationWebhookTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private const SECRET = 'test-ncs-signing-secret';

    private int $notice = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
        config(['agora.ncs_secret' => self::SECRET]);
    }

    protected function tearDown(): void
    {
        CallSession::clearBootedModels();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ gate and authentication

    public function test_the_webhook_is_off_with_a_404_while_no_secret_is_configured(): void
    {
        config(['agora.ncs_secret' => null]);
        $body = $this->event('lvz_1_x', 1, 1, time());

        $this->deliver($body)->assertNotFound();
        $this->deliver($body, 'garbage')->assertNotFound();
        $this->deliver($body, null)->assertNotFound();

        config(['agora.ncs_secret' => '']);
        $this->deliver($body)->assertNotFound();
    }

    public function test_a_missing_or_wrong_signature_is_rejected_before_anything_is_processed(): void
    {
        [$boy, $girl] = [$this->boy(200), $this->girl()];
        $call = $this->answeredCall($boy, $girl);
        $body = $this->event($call->channel_name, $girl->id, 1, time());

        $this->deliver($body, null)->assertUnauthorized();
        $this->deliver($body, 'deadbeef')->assertUnauthorized();
        $this->deliver($body, hash_hmac('sha256', $body.' ', self::SECRET))->assertUnauthorized();
        $this->deliver($body, hash_hmac('sha256', $body, 'another-secret'))->assertUnauthorized();
        // The HMAC-SHA1 header is not accepted in place of V2.
        $this->call('POST', '/api/v1/agora/notifications', [], [], [], $this->headers(['HTTP_AGORA_SIGNATURE' => hash_hmac('sha1', $body, self::SECRET)]), $body)->assertUnauthorized();
        // Rejected deliveries are not remembered as processed.
        $this->assertFalse(Cache::has('agora-ncs:'.sha1('notice-1')));

        $this->assertSame('ongoing', $call->fresh()->status);
    }

    public function test_the_signature_is_checked_before_the_body_is_parsed(): void
    {
        $this->deliver('{not json', 'bad')->assertUnauthorized();
        $this->deliver('{not json')->assertStatus(422);
        $this->deliver('"just a string"')->assertStatus(422);
    }

    public function test_the_console_health_check_gets_a_200_json_body(): void
    {
        $body = json_encode(['noticeId' => 'health-1', 'productId' => 1, 'eventType' => 108, 'notifyMs' => 1, 'payload' => ['channelName' => 'test_webhook', 'uid' => 12121212]]);

        $this->deliver($body)->assertOk()->assertExactJson(['ok' => true]);
        $this->deliver($body)->assertOk()->assertExactJson(['ok' => true]);
        $this->deliver($body, null)->assertUnauthorized();
        $this->deliver(json_encode(['payload' => ['channelName' => 'test_webhook']]))->assertOk()->assertJsonPath('ok', true);
    }

    public function test_the_route_has_no_throttle_middleware_and_needs_no_member_authentication(): void
    {
        $route = app('router')->getRoutes()->getByName('api.agora.notifications');

        $this->assertNotNull($route);
        $this->assertSame(['POST'], $route->methods());
        $this->assertSame('api/v1/agora/notifications', $route->uri());
        $this->assertNotContains('auth:sanctum', $route->gatherMiddleware());
        foreach ($route->gatherMiddleware() as $middleware) {
            $this->assertIsString($middleware);
            $this->assertStringNotContainsString('throttle', $middleware, 'a route throttle could block genuine Agora deliveries');
        }
    }

    // ------------------------------------------------------------------ leave events that end calls

    public function test_a_callee_leaving_ends_the_ongoing_call_at_agoras_timestamp_and_bills_only_minutes_started_before_it(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $answeredAt = $call->answered_at;
        $this->assertSame(460, $this->coinBalance($boy));

        // Realistic heartbeats for the first minute; the notification then arrives 60 s late (T+120).
        $this->travel(60)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->assertSame(2, $call->fresh()->billed_minutes);
        $this->travel(60)->seconds();
        $leftAt = $answeredAt->timestamp + 90;

        $this->deliver($this->event($call->channel_name, $girl->id, 1, $leftAt))->assertOk()->assertExactJson(['ok' => true]);

        $row = $call->fresh();
        $this->assertSame('ended', $row->status);
        $this->assertSame('hangup', $row->end_reason);
        $this->assertSame($girl->id, $row->ended_by_user_id);
        $this->assertSame($leftAt, $row->ended_at->timestamp, 'ended at Agora ts, not at delivery time (T+120)');
        $this->assertSame(2, $row->billed_minutes, 'minute 3 is due at T+120 but the user left at T+90');
        $this->assertSame(80, $row->coins_charged);
        $this->assertSame(480, $row->host_earnings_paise);
        $this->assertSame(420, $this->coinBalance($boy));
        $this->assertSame(480, $this->earningsBalance($girl));
        $this->assertSame(
            ["call:{$call->id}:minute:1", "call:{$call->id}:minute:2"],
            WalletLedgerEntry::query()->where('idempotency_key', 'like', "call:{$call->id}:minute:%")->where('idempotency_key', 'not like', '%:earning')->orderBy('id')->pluck('idempotency_key')->all(),
        );
        $this->assertSame(
            ["call:{$call->id}:minute:1:earning", "call:{$call->id}:minute:2:earning"],
            WalletLedgerEntry::query()->where('idempotency_key', 'like', "call:{$call->id}:minute:%:earning")->orderBy('id')->pluck('idempotency_key')->all(),
        );
    }

    public function test_the_caller_leaving_normally_ends_the_call_as_a_hangup_by_the_caller(): void
    {
        $boy = $this->boy(500);
        $call = $this->answeredCall($boy, $this->girl());
        $this->travel(20)->seconds();

        $this->deliver($this->event($call->channel_name, $boy->id, 1, $call->answered_at->timestamp + 20))->assertOk();

        $row = $call->fresh();
        $this->assertSame('ended', $row->status);
        $this->assertSame($boy->id, $row->ended_by_user_id);
        $this->assertSame(1, $row->billed_minutes);
    }

    public function test_the_billing_cutoff_is_exact_at_the_minute_boundary(): void
    {
        $boy = $this->boy(500);
        $call = $this->answeredCall($boy, $this->girl());
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->travel(59)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->actingAs($call->callee)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->travel(30)->seconds();

        // 59 s after answer is still minute 1 even though 89 s have passed in real time.
        $this->deliver($this->event($call->channel_name, $boy->id, 1, $call->answered_at->timestamp + 59))->assertOk();

        $this->assertSame(1, $call->fresh()->billed_minutes);
        $this->assertSame(460, $this->coinBalance($boy));
    }

    public function test_a_kick_or_an_expired_token_ends_the_call_as_connection_lost(): void
    {
        foreach ([3, 12] as $reason) {
            $boy = $this->boy(500);
            $girl = $this->girl();
            $call = $this->answeredCall($boy, $girl, 'video', "call-key-reason-{$reason}");
            $this->travel(10)->seconds();

            $this->deliver($this->event($call->channel_name, $boy->id, $reason, $call->answered_at->timestamp + 10))->assertOk();

            $row = $call->fresh();
            $this->assertSame('ended', $row->status, "reason {$reason}");
            $this->assertSame('connection_lost', $row->end_reason);
            $this->assertNull($row->ended_by_user_id);
            $this->assertSame($call->answered_at->timestamp + 10, $row->ended_at->timestamp);
        }
    }

    public function test_the_live_broadcast_leave_event_104_is_handled_like_108(): void
    {
        $boy = $this->boy(500);
        $call = $this->answeredCall($boy, $this->girl());
        $this->travel(10)->seconds();

        $this->deliver($this->event($call->channel_name, $boy->id, 1, $call->answered_at->timestamp + 10, eventType: 104))->assertOk();

        $this->assertSame('ended', $call->fresh()->status);
    }

    public function test_a_ringing_call_whose_caller_leaves_is_cancelled(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];
        $call = CallSession::query()->findOrFail($id);
        $this->travel(5)->seconds();

        $this->deliver($this->event($call->channel_name, $boy->id, 1, now()->timestamp - 2))->assertOk();

        $row = $call->fresh();
        $this->assertSame('cancelled', $row->status);
        $this->assertSame('cancelled', $row->end_reason);
        $this->assertSame($boy->id, $row->ended_by_user_id);
        $this->assertSame(0, $row->billed_minutes);
        $this->assertSame(500, $this->coinBalance($boy));
    }

    public function test_a_ringing_call_ignores_a_callee_leave_and_a_caller_network_drop(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = CallSession::query()->findOrFail($this->startVideoCall($boy, $girl)['call']['id']);
        $this->travel(5)->seconds();

        $this->deliver($this->event($call->channel_name, $girl->id, 1, now()->timestamp))->assertOk();
        $this->deliver($this->event($call->channel_name, $boy->id, 10, now()->timestamp))->assertOk();

        $this->assertSame('ringing', $call->fresh()->status);
    }

    public function test_a_caller_leave_after_the_ring_expired_leaves_the_call_missed(): void
    {
        $boy = $this->boy(500);
        $call = CallSession::query()->findOrFail($this->startVideoCall($boy, $this->girl())['call']['id']);
        $this->travel(60)->seconds();

        $this->deliver($this->event($call->channel_name, $boy->id, 1, now()->timestamp - 5))->assertOk();

        $this->assertSame('missed', $call->fresh()->status);
        $this->assertSame('timeout', $call->fresh()->end_reason);
    }

    public function test_a_leave_that_happened_before_the_call_was_answered_does_not_end_it(): void
    {
        // The caller left and rejoined while ringing; Agora's notification arrives after the callee accepted.
        $boy = $this->boy(500);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];
        $this->travel(10)->seconds();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/accept")->assertOk();
        $call = CallSession::query()->findOrFail($id);
        $this->travel(2)->seconds();

        $this->deliver($this->event($call->channel_name, $boy->id, 1, $call->answered_at->timestamp - 5))->assertOk();

        $this->assertSame('ongoing', $call->fresh()->status);
    }

    public function test_the_ban_is_queued_when_a_notification_ends_the_call(): void
    {
        config(['agora.rest.customer_id' => 'id', 'agora.rest.customer_secret' => 'secret']);
        Queue::fake();
        $boy = $this->boy(500);
        $call = $this->answeredCall($boy, $this->girl());
        $this->travel(10)->seconds();

        $this->deliver($this->event($call->channel_name, $boy->id, 1, now()->timestamp))->assertOk();

        Queue::assertPushed(BanCallChannel::class, 1);
        Queue::assertPushed(BanCallChannel::class, fn (BanCallChannel $job): bool => $job->callId === $call->id);
    }

    // ------------------------------------------------------------------ ignored events

    public function test_network_and_other_non_final_reasons_are_ignored(): void
    {
        $boy = $this->boy(500);
        $call = $this->answeredCall($boy, $this->girl());
        $this->travel(10)->seconds();

        foreach ([2, 4, 5, 9, 10, 99, 999, 0, 7] as $reason) {
            $this->deliver($this->event($call->channel_name, $boy->id, $reason, now()->timestamp))->assertOk();
            $this->assertSame('ongoing', $call->fresh()->status, "reason {$reason}");
        }
    }

    public function test_a_uid_that_is_not_a_participant_is_ignored(): void
    {
        $boy = $this->boy(500);
        $call = $this->answeredCall($boy, $this->girl());
        $stranger = $this->boy();

        $this->deliver($this->event($call->channel_name, $stranger->id, 1, now()->timestamp))->assertOk();
        $this->deliver($this->event($call->channel_name, 0, 1, now()->timestamp))->assertOk();

        $this->assertSame('ongoing', $call->fresh()->status);
    }

    public function test_an_unknown_channel_is_ignored(): void
    {
        $boy = $this->boy(500);
        $call = $this->answeredCall($boy, $this->girl());

        $this->deliver($this->event('lvz_999999_unknown', $boy->id, 1, now()->timestamp))->assertOk()->assertJsonPath('ok', true);

        $this->assertSame('ongoing', $call->fresh()->status);
    }

    public function test_other_products_and_events_are_ignored(): void
    {
        $boy = $this->boy(500);
        $call = $this->answeredCall($boy, $this->girl());

        $this->deliver($this->event($call->channel_name, $boy->id, 1, now()->timestamp, productId: 3))->assertOk();
        $this->deliver($this->event($call->channel_name, $boy->id, 1, now()->timestamp, productId: 0))->assertOk();
        $this->deliver($this->event($call->channel_name, $boy->id, 1, now()->timestamp, eventType: 107))->assertOk();
        $this->deliver($this->event($call->channel_name, $boy->id, 1, now()->timestamp, eventType: 103))->assertOk();
        $this->deliver(json_encode(['noticeId' => 'n-x', 'productId' => 1, 'eventType' => 108, 'payload' => ['channelName' => $call->channel_name]]))->assertOk();

        $this->assertSame('ongoing', $call->fresh()->status);
    }

    public function test_a_terminal_call_is_left_untouched(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->travel(30)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        $before = $call->fresh()->only(['status', 'end_reason', 'ended_at', 'ended_by_user_id', 'billed_minutes', 'coins_charged']);
        $ledger = WalletLedgerEntry::query()->count();
        $this->travel(5)->seconds();

        // Out-of-order or late: the other participant's leave, a kick caused by our own ban, a network drop.
        $this->deliver($this->event($call->channel_name, $girl->id, 1, now()->timestamp))->assertOk();
        $this->deliver($this->event($call->channel_name, $girl->id, 3, now()->timestamp))->assertOk();
        $this->deliver($this->event($call->channel_name, $boy->id, 12, now()->timestamp))->assertOk();

        $this->assertEquals($before, $call->fresh()->only(array_keys($before)));
        $this->assertSame($ledger, WalletLedgerEntry::query()->count());
    }

    public function test_a_duplicate_notice_id_is_processed_once(): void
    {
        $boy = $this->boy(500);
        $call = $this->answeredCall($boy, $this->girl());
        $this->travel(10)->seconds();
        $body = $this->event($call->channel_name, $boy->id, 1, now()->timestamp, noticeId: 'dup-notice-1');

        $this->deliver($body)->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSame('ended', $call->fresh()->status);

        // If the duplicate were processed again it would end this re-opened call; the dedupe key stops it.
        CallSession::query()->whereKey($call->id)->update(['status' => 'ongoing', 'end_reason' => null, 'ended_at' => null, 'ended_by_user_id' => null]);
        $this->assertSame('ongoing', $call->fresh()->status);
        $this->deliver($body)->assertOk()->assertJsonPath('ignored', true);

        $this->assertSame('ongoing', $call->fresh()->status);
        $this->assertTrue(Cache::has('agora-ncs:'.sha1('dup-notice-1')));
    }

    public function test_distinct_notice_ids_are_independent(): void
    {
        $boy = $this->boy(500);
        $call = $this->answeredCall($boy, $this->girl());
        $this->travel(10)->seconds();

        // Distinct notice ids are independent of one another.
        $this->deliver($this->event($call->channel_name, $boy->id, 10, now()->timestamp, noticeId: 'a'))->assertOk();
        $this->deliver($this->event($call->channel_name, $boy->id, 1, now()->timestamp, noticeId: 'b'))->assertOk();

        $this->assertSame('ended', $call->fresh()->status);
    }

    public function test_a_future_timestamp_is_clamped_to_now(): void
    {
        $boy = $this->boy(500);
        $call = $this->answeredCall($boy, $this->girl());
        $this->travel(10)->seconds();

        $this->deliver($this->event($call->channel_name, $boy->id, 1, now()->timestamp + 3600))->assertOk();

        $row = $call->fresh();
        $this->assertSame('ended', $row->status);
        $this->assertLessThanOrEqual(now()->timestamp, $row->ended_at->timestamp);
        $this->assertSame(1, $row->billed_minutes);
    }

    public function test_a_processing_failure_answers_503_and_a_redelivery_is_processed(): void
    {
        $boy = $this->boy(500);
        $call = $this->answeredCall($boy, $this->girl());
        $this->travel(10)->seconds();
        $body = $this->event($call->channel_name, $boy->id, 1, now()->timestamp, noticeId: 'retry-notice');
        CallSession::updating(function (): void {
            throw new \RuntimeException('database unavailable');
        });

        $this->deliver($body)->assertStatus(503)->assertExactJson(['ok' => false]);
        $this->assertFalse(Cache::has('agora-ncs:'.sha1('retry-notice')), 'a failed attempt is not remembered as processed');
        $this->assertSame('ongoing', $call->fresh()->status);

        CallSession::flushEventListeners();
        $this->deliver($body)->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSame('ended', $call->fresh()->status);
    }

    // ------------------------------------------------------------------ hardening (tester additions)

    public function test_an_uppercase_hex_signature_is_accepted(): void
    {
        $boy = $this->boy(500);
        $call = $this->answeredCall($boy, $this->girl());
        $this->travel(10)->seconds();
        $body = $this->event($call->channel_name, $boy->id, 1, now()->timestamp);

        $this->deliver($body, strtoupper(hash_hmac('sha256', $body, self::SECRET)))->assertOk();

        $this->assertSame('ended', $call->fresh()->status);
    }

    public function test_a_valid_signature_for_another_body_is_rejected_and_changes_nothing(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->travel(10)->seconds();
        $benign = $this->event($call->channel_name, $boy->id, 2, now()->timestamp);
        $tampered = $this->event($call->channel_name, $boy->id, 1, now()->timestamp);

        $this->deliver($tampered, hash_hmac('sha256', $benign, self::SECRET))->assertUnauthorized();
        // Same bytes except for the reason digit.
        $this->deliver(str_replace('"reason":2', '"reason":1', $benign), hash_hmac('sha256', $benign, self::SECRET))->assertUnauthorized();

        $this->assertSame('ongoing', $call->fresh()->status);
    }

    public function test_an_oversized_body_is_rejected_by_signature_or_ignored_without_ending_the_call(): void
    {
        $boy = $this->boy(500);
        $call = $this->answeredCall($boy, $this->girl());
        $big = json_encode(['noticeId' => 'big', 'productId' => 1, 'eventType' => 108, 'payload' => ['channelName' => $call->channel_name, 'uid' => $boy->id, 'reason' => 1, 'ts' => now()->timestamp, 'pad' => str_repeat('A', 2_000_000)]]);

        $this->deliver($big, 'bad')->assertUnauthorized();
        $this->deliver($big, null)->assertUnauthorized();
        $this->assertSame('ongoing', $call->fresh()->status);
        // Signed and well-formed, the padding is simply ignored and the leave is honoured.
        $this->deliver($big)->assertOk();
        $this->assertSame('ended', $call->fresh()->status);
    }

    public function test_an_oversized_notice_id_is_ignored(): void
    {
        $boy = $this->boy(500);
        $call = $this->answeredCall($boy, $this->girl());
        $this->travel(10)->seconds();

        $this->deliver($this->event($call->channel_name, $boy->id, 1, now()->timestamp, noticeId: str_repeat('n', 201)))->assertOk()->assertJsonPath('ignored', true);

        $this->assertSame('ongoing', $call->fresh()->status);
    }

    public function test_a_leave_timestamp_far_in_the_past_does_not_end_a_call_answered_later_but_a_far_future_one_is_clamped(): void
    {
        $boy = $this->boy(500);
        $call = $this->answeredCall($boy, $this->girl());
        $this->travel(10)->seconds();

        foreach ([1, 86_400 * 365, now()->timestamp - 7200] as $ts) {
            $this->deliver($this->event($call->channel_name, $boy->id, 1, $ts, noticeId: "past-{$ts}"))->assertOk();
            $this->assertSame('ongoing', $call->fresh()->status, "ts {$ts}");
        }

        // Milliseconds far in the future are treated as seconds-scale and clamped to now; never billed beyond reality.
        $this->deliver($this->event($call->channel_name, $boy->id, 1, now()->timestamp * 1000 + 999_999_999_999, noticeId: 'future-ms'))->assertOk();
        $row = $call->fresh();
        $this->assertSame('ended', $row->status);
        $this->assertLessThanOrEqual(now()->timestamp, $row->ended_at->timestamp);
        $this->assertSame(1, $row->billed_minutes);
        $this->assertSame(460, $this->coinBalance($boy));
    }

    public function test_a_missing_or_invalid_timestamp_is_ignored_instead_of_meaning_now(): void
    {
        $boy = $this->boy(500);
        $call = $this->answeredCall($boy, $this->girl());
        $this->travel(10)->seconds();

        foreach (['absent' => null, 'soon' => 'soon', 'zero' => 0, 'negative' => -5, 'float' => 1.5, 'null' => null, 'array' => [1], 'bool' => true, 'empty' => '', 'decimal string' => '12.5'] as $label => $ts) {
            $payload = ['channelName' => $call->channel_name, 'uid' => $boy->id, 'reason' => 1];
            if ($label !== 'absent') {
                $payload['ts'] = $ts;
            }
            $body = (string) json_encode(['noticeId' => "bad-ts-{$label}", 'productId' => 1, 'eventType' => 108, 'payload' => $payload]);

            $this->deliver($body)->assertOk()->assertJsonPath('ignored', true);
            $this->assertSame('ongoing', $call->fresh()->status, "ts {$label}");
        }
    }

    public function test_a_timestamp_sent_as_a_digit_string_is_accepted(): void
    {
        $boy = $this->boy(500);
        $call = $this->answeredCall($boy, $this->girl());
        $this->travel(30)->seconds();
        $ts = $call->answered_at->timestamp + 20;
        $body = (string) json_encode(['noticeId' => 'str-ts', 'productId' => 1, 'eventType' => 108, 'payload' => ['channelName' => $call->channel_name, 'uid' => (string) $boy->id, 'reason' => '1', 'ts' => (string) $ts]]);

        $this->deliver($body)->assertOk()->assertExactJson(['ok' => true]);

        $row = $call->fresh();
        $this->assertSame('ended', $row->status);
        $this->assertSame($ts, $row->ended_at->timestamp);
    }

    public function test_a_webhook_then_a_late_hangup_and_a_redelivery_never_double_charge(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        foreach ([30, 40] as $step) {
            $this->travel($step)->seconds();
            $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
            $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        }
        $this->assertSame('ongoing', $call->fresh()->status);
        $body = $this->event($call->channel_name, $girl->id, 1, $call->answered_at->timestamp + 75, noticeId: 'race-1');

        $this->deliver($body)->assertOk();
        $afterWebhook = $call->fresh()->only(['status', 'billed_minutes', 'coins_charged', 'host_earnings_paise']);
        $ledger = WalletLedgerEntry::query()->count();
        $boyBalance = $this->coinBalance($boy);
        $hostBalance = $this->earningsBalance($girl);

        // Retried delivery (same notice), a fresh notice for the same leave, and the client's own hangup afterwards.
        $this->deliver($body)->assertOk();
        $this->deliver($this->event($call->channel_name, $girl->id, 1, $call->answered_at->timestamp + 75, noticeId: 'race-2'))->assertOk();
        $this->travel(5)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end");

        $this->assertEquals($afterWebhook, $call->fresh()->only(array_keys($afterWebhook)));
        $this->assertSame(2, $call->fresh()->billed_minutes);
        $this->assertSame($ledger, WalletLedgerEntry::query()->count());
        $this->assertSame($boyBalance, $this->coinBalance($boy));
        $this->assertSame($hostBalance, $this->earningsBalance($girl));
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:1")->count());
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:2")->count());
        $this->assertSame(0, WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:3")->count());
    }

    public function test_a_hangup_then_the_webhook_does_not_charge_again(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->travel(65)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        $before = $call->fresh()->only(['status', 'billed_minutes', 'coins_charged', 'ended_at']);
        $ledger = WalletLedgerEntry::query()->count();

        $this->deliver($this->event($call->channel_name, $girl->id, 1, now()->timestamp))->assertOk();
        $this->deliver($this->event($call->channel_name, $boy->id, 12, now()->timestamp))->assertOk();

        $this->assertEquals($before, $call->fresh()->only(array_keys($before)));
        $this->assertSame($ledger, WalletLedgerEntry::query()->count());
    }

    // ------------------------------------------------------------------ rate limiting of failed verifications

    public function test_only_failed_signature_checks_are_rate_limited_per_ip_and_valid_deliveries_are_never_throttled(): void
    {
        $boy = $this->boy(500);
        $call = $this->answeredCall($boy, $this->girl());
        $this->travel(10)->seconds();
        $attacker = ['REMOTE_ADDR' => '203.0.113.50'];
        $body = $this->event($call->channel_name, $boy->id, 1, now()->timestamp);

        for ($attempt = 1; $attempt <= 60; $attempt++) {
            $this->deliver($body, 'bad-signature', $attacker)->assertUnauthorized();
        }
        $this->deliver($body, 'bad-signature', $attacker)->assertStatus(429)->assertHeader('Retry-After');
        $this->deliver($body, null, $attacker)->assertStatus(429);

        // Another address is not affected.
        $this->deliver($body, 'bad-signature', ['REMOTE_ADDR' => '203.0.113.51'])->assertUnauthorized();

        // A validly signed request from the throttled address is still processed.
        $this->deliver($body, '', $attacker)->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSame('ended', $call->fresh()->status);
    }

    public function test_valid_deliveries_do_not_consume_the_invalid_request_budget(): void
    {
        $address = ['REMOTE_ADDR' => '203.0.113.60'];

        for ($i = 0; $i < 80; $i++) {
            $this->deliver($this->event('lvz_999_unknown', 1, 1, time()), '', $address)->assertOk();
        }
        for ($i = 0; $i < 60; $i++) {
            $this->deliver($this->event('lvz_999_unknown', 1, 1, time()), 'bad', $address)->assertUnauthorized();
        }
        $this->deliver($this->event('lvz_999_unknown', 1, 1, time()), 'bad', $address)->assertStatus(429);
    }

    public function test_the_feature_being_off_is_not_rate_limited_and_stays_a_404(): void
    {
        config(['agora.ncs_secret' => null]);

        for ($i = 0; $i < 70; $i++) {
            $this->deliver($this->event('lvz_1_x', 1, 1, time()), 'bad')->assertNotFound();
        }
    }

    // ------------------------------------------------------------------ realtime refresh

    public function test_both_participants_are_told_to_refresh_when_a_notification_ends_the_call(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->travel(10)->seconds();
        Event::fake([MemberPageUpdated::class]);

        $this->deliver($this->event($call->channel_name, $girl->id, 1, now()->timestamp))->assertOk();

        Event::assertDispatchedTimes(MemberPageUpdated::class, 2);
        foreach ([$boy->id, $girl->id] as $userId) {
            Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $userId
                && $event->resources === ['calls', 'wallet', 'earnings', 'home', 'notifications'] && $event->audienceRole === null);
        }
    }

    public function test_a_cancelled_ringing_call_is_announced_to_both_participants(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = CallSession::query()->findOrFail($this->startVideoCall($boy, $girl)['call']['id']);
        $this->travel(5)->seconds();
        Event::fake([MemberPageUpdated::class]);

        $this->deliver($this->event($call->channel_name, $boy->id, 1, now()->timestamp - 2))->assertOk();

        $this->assertSame('cancelled', $call->fresh()->status);
        Event::assertDispatchedTimes(MemberPageUpdated::class, 2);
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $boy->id);
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $girl->id);
    }

    public function test_nothing_is_announced_when_the_call_does_not_change(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->travel(10)->seconds();
        Event::fake([MemberPageUpdated::class]);

        $this->deliver($this->event($call->channel_name, $boy->id, 10, now()->timestamp))->assertOk(); // network drop
        $this->deliver($this->event($call->channel_name, $boy->id, 1, $call->answered_at->timestamp - 5))->assertOk(); // before answer
        $this->deliver($this->event('lvz_999_unknown', $boy->id, 1, now()->timestamp))->assertOk();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        Event::fake([MemberPageUpdated::class]); // forget the member API's own broadcasts
        $this->deliver($this->event($call->channel_name, $girl->id, 1, now()->timestamp))->assertOk(); // already terminal

        Event::assertNotDispatched(MemberPageUpdated::class);
    }

    public function test_a_broadcast_failure_never_fails_the_webhook(): void
    {
        $boy = $this->boy(500);
        $call = $this->answeredCall($boy, $this->girl());
        $this->travel(10)->seconds();
        Event::listen(MemberPageUpdated::class, function (): void {
            throw new \RuntimeException('broadcaster down');
        });

        $this->deliver($this->event($call->channel_name, $boy->id, 1, now()->timestamp))->assertOk()->assertExactJson(['ok' => true]);

        $this->assertSame('ended', $call->fresh()->status);
    }

    // ------------------------------------------------------------------ helpers

    private function event(string $channel, int $uid, int $reason, int $ts, int $eventType = 108, int $productId = 1, ?string $noticeId = null): string
    {
        return (string) json_encode([
            'noticeId' => $noticeId ?? 'notice-'.(++$this->notice),
            'productId' => $productId,
            'eventType' => $eventType,
            'notifyMs' => $ts * 1000,
            'sid' => 'sid-1',
            'payload' => ['channelName' => $channel, 'uid' => $uid, 'platform' => 1, 'clientSeq' => 1, 'ts' => $ts, 'reason' => $reason, 'duration' => 30],
        ]);
    }

    /** Post the raw body. The signature defaults to a valid one; null sends none. */
    private function deliver(string $rawBody, ?string $signature = '', array $server = []): TestResponse
    {
        $extra = [];
        if ($signature !== null) {
            $extra['HTTP_AGORA_SIGNATURE_V2'] = $signature === '' ? hash_hmac('sha256', $rawBody, self::SECRET) : $signature;
        }

        return $this->call('POST', '/api/v1/agora/notifications', [], [], [], $this->headers($extra) + $server, $rawBody);
    }

    /** @param array<string,string> $extra */
    private function headers(array $extra): array
    {
        return ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'] + $extra;
    }
}
