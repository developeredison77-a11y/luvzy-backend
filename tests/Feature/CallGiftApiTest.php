<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallGift;
use App\Models\CallGiftRequest;
use App\Models\CallSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/**
 * In-call gifts over HTTP. Seeded video rate 40 coins/min and 30% host share: a boy funded with 440 coins has 400
 * left once minute 1 is charged, so with the 100-coin reserve he can send at most 300 coins (worth 1800 paise).
 */
final class CallGiftApiTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private const KEY = 'gift-key-0000001';

    private const KEY_2 = 'gift-key-0000002';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
    }

    /** @return array{0:User,1:User,2:CallSession} */
    private function ongoing(int $coins = 440, string $key = 'call-key-000001'): array
    {
        $boy = $this->boy($coins);
        $girl = $this->girl();

        return [$boy, $girl, $this->answeredCall($boy, $girl, 'video', $key)];
    }

    private function send(User $as, CallSession $call, int $coins, string $key = self::KEY)
    {
        return $this->actingAs($as)->postJson("/api/v1/calls/{$call->id}/gifts", ['gift_id' => $this->giftFor($coins)->id, 'idempotency_key' => $key]);
    }

    private function ask(User $as, CallSession $call, int $coins)
    {
        return $this->actingAs($as)->postJson("/api/v1/calls/{$call->id}/gift-requests", ['gift_id' => $this->giftFor($coins)->id]);
    }

    private function show(User $as, CallSession $call): array
    {
        return $this->actingAs($as)->getJson("/api/v1/calls/{$call->id}")->assertOk()->json('data.call');
    }

    public function test_send_happy_path_returns_the_gift_and_the_callers_payload(): void
    {
        [$boy, $girl, $call] = $this->ongoing();

        $response = $this->send($boy, $call, 300)->assertOk()
            ->assertJsonPath('data.gift.coins', 300)
            ->assertJsonPath('data.call.gifts.coins_sent', 300)
            ->assertJsonPath('data.call.billing.balance', 100)
            ->assertJsonPath('data.call.gift_options.max_sendable', 0)
            ->assertJsonPath('data.call.gift_options.can_send', false)
            ->assertJsonPath('data.gift.name', 'Test gift 300')
            ->assertJsonPath('data.gift.gift_id', $this->giftFor(300)->id)
            ->assertJsonPath('data.gift.image_url', null)
            ->assertJsonStructure(['data' => ['gift' => ['id', 'gift_id', 'name', 'image_url', 'coins', 'created_at']]]);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(100, $this->coinBalance($boy));
        $this->assertSame(240 + 1800, $this->earningsBalance($girl));
        $this->assertSame(1, CallGift::query()->count());
    }

    public function test_request_accept_decline_and_cancel_happy_paths(): void
    {
        [$boy, $girl, $call] = $this->ongoing();

        $created = $this->ask($girl, $call, 200)->assertOk()
            ->assertJsonPath('data.gift_request.coins', 200)
            ->assertJsonPath('data.gift_request.status', 'pending')
            ->assertJsonPath('data.gift_request.mine', true)
            ->assertJsonPath('data.call.gift_request.mine', true)
            ->json('data.gift_request.id');

        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$created}/cancel")->assertOk()
            ->assertJsonPath('data.gift_request.status', 'cancelled')
            ->assertJsonPath('data.call.gift_request', null);

        // Cancelling starts the same cooldown as a decline or an expiry.
        $this->ask($girl, $call, 200)->assertStatus(429);
        $this->travel(21)->seconds();
        CallSession::query()->whereKey($call->id)->update(['caller_last_seen_at' => now(), 'callee_last_seen_at' => now()]);
        $second = $this->ask($girl, $call, 200)->assertOk()->json('data.gift_request.id');
        $this->assertNotSame($created, $second);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$second}/decline")->assertOk()
            ->assertJsonPath('data.gift_request.status', 'declined')
            ->assertJsonPath('data.gift_request.mine', false);

        $this->travel(21)->seconds();
        CallSession::query()->whereKey($call->id)->update(['caller_last_seen_at' => now(), 'callee_last_seen_at' => now()]);
        $third = $this->ask($girl, $call, 150)->assertOk()->json('data.gift_request.id');
        $this->travel(2)->seconds();
        CallSession::query()->whereKey($call->id)->update(['caller_last_seen_at' => now(), 'callee_last_seen_at' => now()]);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$third}/accept", ['idempotency_key' => self::KEY])
            ->assertOk()
            ->assertJsonPath('data.gift.coins', 150)
            ->assertJsonPath('data.call.gifts.coins_sent', 150)
            ->assertJsonPath('data.call.gift_request', null);
        $this->assertSame(CallGiftRequest::STATUS_ACCEPTED, CallGiftRequest::query()->findOrFail($third)->status);
        // 440 - minute 1 (40) - minute 2 prepaid inside the lookahead window (40) - gift (150).
        $this->assertSame(210, $this->coinBalance($boy));

        // A repeat of the accept with the same key is the same gift; a decline of a closed request is 409.
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$third}/accept", ['idempotency_key' => self::KEY])
            ->assertOk()->assertJsonPath('data.gift.coins', 150);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$third}/decline")->assertStatus(409);
        $this->assertSame(210, $this->coinBalance($boy));
    }

    public function test_a_gift_he_cannot_afford_is_422_with_the_balance_for_the_caller_only(): void
    {
        [$boy, $girl, $call] = $this->ongoing();

        $this->send($boy, $call, 301)->assertStatus(422)
            ->assertJsonPath('reserve_coins', 100)
            ->assertJsonPath('max_sendable', 300)
            ->assertJsonPath('balance', 400)
            ->assertJsonPath('message', "You don't have enough coins for this gift. 100 coins always stay in your balance.")
            ->assertJsonStructure(['message', 'errors' => ['gift_id']]);

        // The host may ask for any gift: her request never checks or reveals his balance.
        $host = $this->ask($girl, $call, 5000)->assertOk();
        $this->assertArrayNotHasKey('balance', $host->json('data.gift_request'));
        $this->assertStringNotContainsString('balance', $host->getContent());
        $this->assertSame(400, $this->coinBalance($boy));
    }

    public function test_an_unknown_or_inactive_gift_is_422_gift_unknown(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $off = $this->giftFor(100, false);

        foreach ([999999, $off->id] as $id) {
            $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gifts", ['gift_id' => $id, 'idempotency_key' => self::KEY])
                ->assertStatus(422)->assertJsonValidationErrors(['gift_id' => 'This gift is no longer available.']);
            $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/gift-requests", ['gift_id' => $id])
                ->assertStatus(422)->assertJsonPath('errors.gift_id.0', 'This gift is no longer available.');
        }
        $this->assertSame(400, $this->coinBalance($boy));
        $this->assertSame(0, CallGift::query()->count());
    }

    public function test_form_validation_rejects_bad_input(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $id = $this->giftFor(100)->id;

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gifts", ['gift_id' => $id, 'idempotency_key' => 'short'])->assertStatus(422)->assertJsonValidationErrors('idempotency_key');
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gifts", ['idempotency_key' => self::KEY])->assertStatus(422)->assertJsonValidationErrors('gift_id');
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gifts", ['gift_id' => 0, 'idempotency_key' => self::KEY])->assertStatus(422)->assertJsonValidationErrors('gift_id');
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gifts", ['gift_id' => (string) $id, 'idempotency_key' => self::KEY])->assertStatus(422)->assertJsonValidationErrors('gift_id');
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gifts", ['gift_id' => $id, 'idempotency_key' => self::KEY, 'expected_coins' => 0])->assertStatus(422)->assertJsonValidationErrors('expected_coins');
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/gift-requests", [])->assertStatus(422)->assertJsonValidationErrors('gift_id');
        $this->assertSame(0, CallGift::query()->count());
    }

    public function test_role_errors_are_403(): void
    {
        [$boy, $girl, $call] = $this->ongoing();

        $this->send($girl, $call, 100)->assertForbidden();
        $this->ask($boy, $call, 100)->assertForbidden();

        $id = $this->ask($girl, $call, 100)->assertOk()->json('data.gift_request.id');
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$id}/accept", ['idempotency_key' => self::KEY])->assertForbidden();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$id}/decline")->assertForbidden();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$id}/cancel")->assertForbidden();
        $this->assertSame(0, CallGift::query()->count());
    }

    public function test_a_non_participant_and_a_request_of_another_call_get_404(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $stranger = $this->boy(1000);

        $this->send($stranger, $call, 100)->assertNotFound();
        $this->ask($stranger, $call, 100)->assertNotFound();
        $id = $this->ask($girl, $call, 100)->assertOk()->json('data.gift_request.id');
        $this->actingAs($stranger)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$id}/decline")->assertNotFound();

        $otherBoy = $this->boy(440);
        $otherGirl = $this->girl();
        $other = $this->answeredCall($otherBoy, $otherGirl, 'video', 'call-key-000002');
        $this->actingAs($otherBoy)->postJson("/api/v1/calls/{$other->id}/gift-requests/{$id}/decline")->assertNotFound();
        $this->actingAs($otherBoy)->postJson("/api/v1/calls/{$other->id}/gift-requests/{$id}/accept", ['idempotency_key' => self::KEY])->assertNotFound();
        $this->actingAs($otherGirl)->postJson("/api/v1/calls/{$other->id}/gift-requests/{$id}/cancel")->assertNotFound();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gift-requests/99999/decline")->assertNotFound();
        $this->assertSame(CallGiftRequest::STATUS_PENDING, CallGiftRequest::query()->findOrFail($id)->status);
    }

    public function test_a_new_request_during_the_cooldown_is_429_with_retry_after(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $id = $this->ask($girl, $call, 100)->assertOk()->json('data.gift_request.id');
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$id}/decline")->assertOk();

        $this->ask($girl, $call, 100)->assertStatus(429)->assertJsonPath('retry_after_seconds', 20);
        $options = $this->show($girl, $call)['gift_options'];
        $this->assertFalse($options['can_request']);
        $this->assertNotNull($options['cooldown_until']);

        $this->travel(21)->seconds();
        CallSession::query()->whereKey($call->id)->update(['caller_last_seen_at' => now(), 'callee_last_seen_at' => now()]);
        $this->assertNull($this->show($girl, $call)['gift_options']['cooldown_until']);
        $this->ask($girl, $call, 100)->assertOk();
    }

    public function test_reusing_a_key_for_a_different_gift_is_422_and_the_same_gift_replays(): void
    {
        [$boy, , $call] = $this->ongoing();

        $first = $this->send($boy, $call, 100)->assertOk()->json('data.gift.id');
        $this->send($boy, $call, 100)->assertOk()->assertJsonPath('data.gift.id', $first);
        $this->send($boy, $call, 150)->assertStatus(422)->assertJsonValidationErrors('idempotency_key');
        $this->assertSame(1, CallGift::query()->count());
        $this->assertSame(300, $this->coinBalance($boy));
    }

    public function test_the_key_reuse_refusal_carries_the_gift_idempotency_message(): void
    {
        [$boy, , $call] = $this->ongoing();

        $this->send($boy, $call, 100)->assertOk();
        $this->send($boy, $call, 150)->assertStatus(422)
            ->assertJsonValidationErrors(['idempotency_key' => __('errors.calls.gift_idempotency_key_reused')]);
        $this->assertSame('This send was already used for a different gift.', __('errors.calls.gift_idempotency_key_reused'));
    }

    public function test_the_host_payload_has_a_fractional_cooldown_until_and_cannot_request_after_a_cancel(): void
    {
        [, $girl, $call] = $this->ongoing();
        $created = $this->ask($girl, $call, 100)->assertOk();
        $id = $created->json('data.gift_request.id');
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}[+-]\d{2}:\d{2}$/',
            (string) $this->show($girl, $call)['gift_request']['expires_at'],
        );
        // The create response carries the same microsecond timestamp as the call payload.
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}[+-]\d{2}:\d{2}$/',
            (string) $created->json('data.gift_request.expires_at'),
        );

        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$id}/cancel")->assertOk();
        $this->ask($girl, $call, 100)->assertStatus(429);

        $options = $this->show($girl, $call)['gift_options'];
        $this->assertFalse($options['can_request']);
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}[+-]\d{2}:\d{2}$/',
            (string) $options['cooldown_until'],
        );
    }

    public function test_the_caller_payload_has_options_and_less_talk_time_after_a_gift(): void
    {
        [$boy, , $call] = $this->ongoing();

        $before = $this->show($boy, $call);
        $this->assertSame(
            ['can_send' => true, 'max_sendable' => 300, 'reserve_coins' => 100, 'limit' => 'balance', 'call_gifts_remaining' => 50, 'call_gift_limit' => 50],
            $before['gift_options'],
        );
        $this->assertSame(['coins_sent' => 0], $before['gifts']);
        $this->assertNull($before['gift_request']);

        $this->send($boy, $call, 100)->assertOk();
        $after = $this->show($boy, $call);
        $this->assertSame(200, $after['gift_options']['max_sendable']);
        $this->assertSame(300, $after['billing']['balance']);
        $this->assertLessThan($before['billing']['talk_seconds_remaining'], $after['billing']['talk_seconds_remaining']);
    }

    public function test_gifts_above_2000_coins_in_one_day_are_never_refused_for_a_daily_total(): void
    {
        [$boy, , $callA] = $this->ongoing(9000);
        $this->send($boy, $callA, 1000)->assertOk();
        $this->send($boy, $callA, 1000, self::KEY_2)->assertOk();
        $this->send($boy, $callA, 1000, 'gift-key-0000003')->assertOk();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$callA->id}/end")->assertOk();

        $callB = $this->answeredCall($boy, $this->girl(), 'video', 'call-key-000002');
        $options = $this->show($boy, $callB)['gift_options'];
        $this->assertSame(['can_send', 'max_sendable', 'reserve_coins', 'limit', 'call_gifts_remaining', 'call_gift_limit'], array_keys($options));
        $this->send($boy, $callB, 1000, 'gift-key-0000004')->assertOk();
        $this->send($boy, $callB, 1000, 'gift-key-0000005')->assertOk();

        $this->assertSame(5000, (int) CallGift::query()->where('sender_user_id', $boy->id)->sum('coins'));
    }

    public function test_the_host_can_request_any_price_and_neither_payload_has_daily_fields(): void
    {
        [$boy, $girl, $call] = $this->ongoing(9000);
        $this->send($boy, $call, 1000)->assertOk();

        $created = $this->ask($girl, $call, 5000)->assertOk();
        $this->assertSame(5000, $created->json('data.gift_request.coins'));
        $view = $this->actingAs($girl)->getJson("/api/v1/calls/{$call->id}")->assertOk();
        $this->assertSame(['can_request', 'cooldown_until', 'call_gifts_remaining', 'call_gift_limit'], array_keys($view->json('data.call.gift_options')));
        foreach (['resets_at', 'max_sendable'] as $needle) {
            $this->assertStringNotContainsString($needle, $view->getContent());
            $this->assertStringNotContainsString($needle, $created->getContent());
        }
    }

    public function test_a_paused_caller_has_no_sendable_amount_and_the_send_is_refused(): void
    {
        [$boy, , $call] = $this->ongoing();
        $boy->forceFill(['coin_spending_paused_at' => now()])->save();

        $options = $this->show($boy, $call)['gift_options'];
        $this->assertSame(0, $options['max_sendable']);
        $this->assertFalse($options['can_send']);
        $this->send($boy, $call, 100)->assertStatus(409);
        $this->assertSame(0, CallGift::query()->count());
    }

    public function test_the_callee_sees_the_request_as_not_hers_to_the_caller_and_never_the_balance(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $this->ask($girl, $call, 5000)->assertOk();
        $this->travel(2)->seconds();
        CallSession::query()->whereKey($call->id)->update(['caller_last_seen_at' => now(), 'callee_last_seen_at' => now()]);

        $callerView = $this->show($boy, $call);
        $this->assertFalse($callerView['gift_request']['mine']);
        $this->assertSame(5000, $callerView['gift_request']['coins']);
        $this->assertGreaterThan(0, $callerView['gift_request']['expires_in_seconds']);
        $this->assertLessThanOrEqual(60, $callerView['gift_request']['expires_in_seconds']);

        $response = $this->actingAs($girl)->getJson("/api/v1/calls/{$call->id}")->assertOk();
        $hostView = $response->json('data.call');
        $this->assertTrue($hostView['gift_request']['mine']);
        $this->assertNull($hostView['billing']);
        $this->assertSame(['can_request', 'cooldown_until', 'call_gifts_remaining', 'call_gift_limit'], array_keys($hostView['gift_options']));
        $this->assertSame(['coins_received', 'earnings'], array_keys($hostView['gifts']));
        $this->assertSame('Test gift 5000', $hostView['gift_request']['name']);
        $this->assertStringNotContainsString('balance', $response->getContent());
        $this->assertStringNotContainsString('max_sendable', $response->getContent());

        // A request above his means is accepted as it is; he is told the limits, not her.
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$callerView['gift_request']['id']}/accept", ['idempotency_key' => self::KEY])
            ->assertStatus(422)->assertJsonPath('max_sendable', 300)->assertJsonPath('reserve_coins', 100);
    }

    public function test_the_hosts_earnings_total_includes_gift_paise(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $this->send($boy, $call, 300)->assertOk();

        $this->assertSame(
            ['paise' => 240, 'amount' => '2.40', 'gift_paise' => 1800, 'total_paise' => 2040, 'total_amount' => '20.40'],
            $this->show($girl, $call)['earnings'],
        );
        $gifts = $this->show($girl, $call)['gifts'];
        $this->assertSame(300, $gifts['coins_received']);
        $this->assertSame(['paise' => 1800, 'amount' => '18.00'], $gifts['earnings']);
        $this->assertNull($this->show($boy, $call)['earnings']);
    }

    public function test_a_free_call_has_no_gift_options_and_refuses_gifts(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl(false);
        $call = $this->answeredCall($boy, $girl);
        $this->assertFalse((bool) $call->is_billable);

        $view = $this->show($boy, $call);
        $this->assertNull($view['gift_options']);
        $this->assertNull($view['gift_request']);
        $this->assertNull($view['gifts']);
        $this->assertNull($this->show($girl, $call)['gift_options']);

        $this->send($boy, $call, 100)->assertStatus(409);
        $this->ask($girl, $call, 100)->assertStatus(409);
        $this->assertSame(500, $this->coinBalance($boy));
    }

    public function test_gifts_are_unavailable_after_the_call_ends(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();

        $this->send($boy, $call, 100)->assertStatus(409);
        $this->ask($girl, $call, 100)->assertStatus(409);
        $ended = $this->show($boy, $call);
        $this->assertNull($ended['gift_options']);
        $this->assertNull($ended['gift_request']);
    }

    public function test_the_mobile_surface_serves_the_same_gift_routes(): void
    {
        [$boy, , $call] = $this->ongoing();

        $this->actingAs($boy)->postJson("/api/mobile/v1/calls/{$call->id}/gifts", ['gift_id' => $this->giftFor(100)->id, 'idempotency_key' => self::KEY_2])
            ->assertOk()->assertJsonPath('data.gift.coins', 100);
    }
}
