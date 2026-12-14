<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\CallGift;
use App\Models\CallGiftRequest;
use App\Models\CallSession;
use App\Models\Gift;
use App\Models\User;
use App\Services\Admin\CoinRevenueSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/**
 * The gift catalog contract: what the apps list, what a send or request freezes, and that old bodies are refused.
 * Video rate 40 coins/min: a boy funded with 440 coins has 400 left after minute 1 (300 sendable).
 */
final class CallGiftCatalogTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private const KEY = 'gift-key-0000001';

    private const KEY_2 = 'gift-key-0000002';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
        Storage::fake('public');
    }

    /** @return array{0:User,1:User,2:CallSession} */
    private function ongoing(): array
    {
        $boy = $this->boy(440);
        $girl = $this->girl();

        return [$boy, $girl, $this->answeredCall($boy, $girl)];
    }

    private function send(User $as, CallSession $call, int $giftId, string $key = self::KEY, array $extra = [])
    {
        return $this->actingAs($as)->postJson("/api/v1/calls/{$call->id}/gifts", ['gift_id' => $giftId, 'idempotency_key' => $key] + $extra);
    }

    private function ask(User $as, CallSession $call, int $giftId)
    {
        return $this->actingAs($as)->postJson("/api/v1/calls/{$call->id}/gift-requests", ['gift_id' => $giftId]);
    }

    private function accept(User $as, CallSession $call, int $id, string $key = self::KEY, array $extra = [])
    {
        return $this->actingAs($as)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$id}/accept", ['idempotency_key' => $key] + $extra);
    }

    private function settle(CallSession $call): void
    {
        $this->travel(2)->seconds();
        CallSession::query()->whereKey($call->id)->update(['caller_last_seen_at' => now(), 'callee_last_seen_at' => now()]);
    }

    private function show(User $as, CallSession $call): array
    {
        return $this->actingAs($as)->getJson("/api/v1/calls/{$call->id}")->assertOk()->json('data.call');
    }

    public function test_the_catalog_lists_active_gifts_in_order_on_both_surfaces(): void
    {
        $user = $this->boy(10);
        Gift::query()->where('code', 'rose')->update(['image_path' => 'gifts/1/abc.png']);
        Gift::query()->where('code', 'kiss')->update(['is_active' => false]);
        Gift::query()->where('code', 'crown')->update(['display_order' => 0]);
        Gift::query()->where('code', 'rose')->update(['display_order' => 1]);

        foreach (['/api/v1/calls/gift-catalog', '/api/mobile/v1/calls/gift-catalog'] as $url) {
            $response = $this->actingAs($user)->getJson($url)->assertOk();
            $this->assertStringContainsString('max-age=60', (string) $response->headers->get('Cache-Control'));
            $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
            $response->assertJsonPath('data.reserve_coins', 100);
            $gifts = $response->json('data.gifts');
            $this->assertCount(15, $gifts);
            $this->assertSame(['id', 'code', 'name', 'coin_price', 'image_url'], array_keys($gifts[0]));
            $this->assertSame('crown', $gifts[0]['code']);
            $this->assertSame('rose', $gifts[1]['code']);
            $this->assertSame(url('storage/gifts/1/abc.png'), $gifts[1]['image_url']);
            $this->assertNull($gifts[2]['image_url']);
            $this->assertNotContains('kiss', array_column($gifts, 'code'));
        }
    }

    public function test_the_catalog_needs_authentication(): void
    {
        $this->getJson('/api/v1/calls/gift-catalog')->assertUnauthorized();
    }

    public function test_a_send_charges_the_price_and_freezes_the_gift_and_later_edits_do_not_change_history(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $rose = Gift::query()->where('code', 'rose')->firstOrFail();
        $rose->update(['image_path' => 'gifts/'.$rose->id.'/pic.png']);

        $this->send($boy, $call, $rose->id)->assertOk()
            ->assertJsonPath('data.gift.gift_id', $rose->id)
            ->assertJsonPath('data.gift.name', 'Rose')
            ->assertJsonPath('data.gift.coins', 5)
            ->assertJsonPath('data.gift.image_url', url('storage/gifts/'.$rose->id.'/pic.png'));
        $this->assertSame(395, $this->coinBalance($boy));
        $this->assertSame(240 + 30, $this->earningsBalance($girl));

        $rose->update(['name' => 'Red rose', 'coin_price' => 50, 'image_path' => null, 'is_active' => false]);
        $row = CallGift::query()->firstOrFail();
        $this->assertSame([5, 'Rose', 'gifts/'.$rose->id.'/pic.png'], [$row->coins, $row->gift_name, $row->gift_image_path]);
        // The replay still answers with the frozen gift.
        $this->send($boy, $call, $rose->id)->assertOk()->assertJsonPath('data.gift.name', 'Rose')->assertJsonPath('data.gift.coins', 5);
    }

    public function test_the_same_key_for_the_same_gift_replays_and_for_another_gift_is_422(): void
    {
        [$boy, , $call] = $this->ongoing();
        $rose = Gift::query()->where('code', 'rose')->firstOrFail();
        $bouquet = Gift::query()->where('code', 'bouquet')->firstOrFail();

        $first = $this->send($boy, $call, $rose->id)->assertOk()->json('data.gift.id');
        $this->send($boy, $call, $rose->id)->assertOk()->assertJsonPath('data.gift.id', $first);
        $this->send($boy, $call, $bouquet->id)->assertStatus(422)->assertJsonValidationErrors('idempotency_key');
        $this->assertSame(1, CallGift::query()->count());
        $this->assertSame(395, $this->coinBalance($boy));
    }

    public function test_expected_coins_must_match_the_current_price_and_is_never_charged(): void
    {
        [$boy, , $call] = $this->ongoing();
        $rose = Gift::query()->where('code', 'rose')->firstOrFail();
        $rose->update(['coin_price' => 8]);

        $this->send($boy, $call, $rose->id, self::KEY, ['expected_coins' => 5])->assertStatus(409)
            ->assertJsonPath('code', 'gift_price_changed')
            ->assertJsonPath('message', "This gift's price just changed. Check it and send again.")
            ->assertJsonPath('gift.id', $rose->id)->assertJsonPath('gift.name', 'Rose')->assertJsonPath('gift.coin_price', 8)
            ->assertJsonPath('gift.image_url', null);
        $this->assertSame(0, CallGift::query()->count());
        $this->assertSame(400, $this->coinBalance($boy));

        $this->send($boy, $call, $rose->id, self::KEY, ['expected_coins' => 8])->assertOk()->assertJsonPath('data.gift.coins', 8);
        $this->assertSame(392, $this->coinBalance($boy));
        // Without expected_coins the current price is charged.
        $this->send($boy, $call, $rose->id, self::KEY_2)->assertOk()->assertJsonPath('data.gift.coins', 8);
    }

    public function test_the_legacy_coins_key_is_refused_on_send_request_and_accept(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $rose = Gift::query()->where('code', 'rose')->firstOrFail();
        $pending = $this->ask($girl, $call, $rose->id)->assertOk()->json('data.gift_request.id');
        $text = 'Gifts are now picked from the gift list. Please update LUVZY to send or ask for gifts.';

        $responses = [
            $this->send($boy, $call, $rose->id, self::KEY, ['coins' => 100]),
            $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gifts", ['coins' => 100, 'idempotency_key' => self::KEY]),
            $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/gift-requests", ['coins' => 100]),
            $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/gift-requests", ['gift_id' => $rose->id, 'coins' => 100]),
            $this->accept($boy, $call, $pending, self::KEY, ['coins' => 100]),
        ];
        foreach ($responses as $response) {
            $response->assertStatus(422)->assertJsonPath('message', $text)->assertJsonPath('errors.coins.0', $text);
        }
        $this->assertSame(0, CallGift::query()->count());
        $this->assertSame(1, CallGiftRequest::query()->count());
        $this->assertSame(400, $this->coinBalance($boy));
    }

    public function test_the_same_pending_gift_returns_the_same_request_and_another_is_409(): void
    {
        [, $girl, $call] = $this->ongoing();
        $rose = Gift::query()->where('code', 'rose')->firstOrFail();
        $bouquet = Gift::query()->where('code', 'bouquet')->firstOrFail();

        $first = $this->ask($girl, $call, $rose->id)->assertOk()
            ->assertJsonPath('data.gift_request.gift_id', $rose->id)->assertJsonPath('data.gift_request.name', 'Rose')
            ->assertJsonPath('data.gift_request.coins', 5)->assertJsonPath('data.call.gift_request.name', 'Rose')
            ->json('data.gift_request.id');
        $this->ask($girl, $call, $rose->id)->assertOk()->assertJsonPath('data.gift_request.id', $first);
        $this->ask($girl, $call, $bouquet->id)->assertStatus(409);
        $this->assertSame(1, CallGiftRequest::query()->count());
    }

    public function test_accept_charges_the_requests_snapshot_after_a_price_edit_or_deactivation(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $rose = Gift::query()->where('code', 'rose')->firstOrFail();
        $id = $this->ask($girl, $call, $rose->id)->assertOk()->json('data.gift_request.id');
        $rose->update(['coin_price' => 90, 'name' => 'Renamed', 'is_active' => false]);
        $this->settle($call);

        $this->accept($boy, $call, $id)->assertOk()
            ->assertJsonPath('data.gift.coins', 5)->assertJsonPath('data.gift.name', 'Rose')->assertJsonPath('data.gift.gift_id', $rose->id);
        $this->assertSame(395, $this->coinBalance($boy));
        $this->assertSame(1, CallGift::query()->where('call_gift_request_id', $id)->count());
        // A repeat of the accept replays.
        $this->accept($boy, $call, $id)->assertOk();
        $this->assertSame(395, $this->coinBalance($boy));
    }

    public function test_a_decline_then_an_accept_and_an_accept_then_a_decline_never_charge_twice_or_flip_state(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $rose = Gift::query()->where('code', 'rose')->firstOrFail();

        $declined = $this->ask($girl, $call, $rose->id)->assertOk()->json('data.gift_request.id');
        $this->settle($call);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$declined}/decline")->assertOk();
        $this->accept($boy, $call, $declined)->assertStatus(409);
        $this->assertSame(0, CallGift::query()->count());
        $this->assertSame(400, $this->coinBalance($boy));
        $this->assertSame('declined', CallGiftRequest::query()->findOrFail($declined)->status);

        $this->travel(61)->seconds();
        CallSession::query()->whereKey($call->id)->update(['caller_last_seen_at' => now(), 'callee_last_seen_at' => now()]);
        $accepted = $this->ask($girl, $call, $rose->id)->assertOk()->json('data.gift_request.id');
        $this->settle($call);
        $this->accept($boy, $call, $accepted, self::KEY_2)->assertOk();
        $balance = $this->coinBalance($boy);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$accepted}/decline")->assertStatus(409);
        $this->assertSame('accepted', CallGiftRequest::query()->findOrFail($accepted)->status);
        $this->assertSame(1, CallGift::query()->count());
        $this->assertSame($balance, $this->coinBalance($boy));
    }

    public function test_an_inactive_or_unknown_gift_cannot_be_requested(): void
    {
        [, $girl, $call] = $this->ongoing();
        $off = Gift::query()->where('code', 'cake')->firstOrFail();
        $off->update(['is_active' => false]);

        $this->ask($girl, $call, $off->id)->assertStatus(422)->assertJsonPath('code', 'gift_unknown')->assertJsonPath('errors.gift_id.0', 'This gift is no longer available.');
        $this->ask($girl, $call, 123456)->assertStatus(422);
        $this->assertSame(0, CallGiftRequest::query()->count());
    }

    public function test_legacy_rows_show_as_coins_gift_and_a_legacy_pending_request_can_be_accepted(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $legacy = CallGiftRequest::query()->create([
            'call_session_id' => $call->id, 'requested_by_user_id' => $girl->id, 'coins' => 120,
            'status' => CallGiftRequest::STATUS_PENDING, 'expires_at' => now()->addSeconds(60),
        ]);
        $this->settle($call);

        $view = $this->show($boy, $call);
        $this->assertSame(['id' => $legacy->id, 'gift_id' => null, 'name' => 'Coins gift', 'image_url' => null, 'coins' => 120], array_intersect_key($view['gift_request'], array_flip(['id', 'gift_id', 'name', 'image_url', 'coins'])));

        $this->accept($boy, $call, $legacy->id)->assertOk()
            ->assertJsonPath('data.gift.coins', 120)->assertJsonPath('data.gift.gift_id', null)->assertJsonPath('data.gift.name', 'Coins gift')->assertJsonPath('data.gift.image_url', null);
        $this->assertSame(280, $this->coinBalance($boy));
        $this->assertNull(CallGift::query()->firstOrFail()->gift_id);
    }

    public function test_the_payload_has_the_latest_gift_only_while_gifts_are_open(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $rose = Gift::query()->where('code', 'rose')->firstOrFail();
        $this->assertArrayNotHasKey('latest', $this->show($boy, $call)['gifts']);

        $gift = $this->send($boy, $call, $rose->id)->assertOk()->json('data.gift');
        foreach ([$boy, $girl] as $viewer) {
            $latest = $this->show($viewer, $call)['gifts']['latest'];
            $this->assertSame(['id' => $gift['id'], 'gift_id' => $rose->id, 'name' => 'Rose', 'image_url' => null, 'coins' => 5, 'from_request' => false], array_diff_key($latest, ['created_at' => 0]));
            $this->assertArrayHasKey('created_at', $latest);
        }

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        $this->assertArrayNotHasKey('latest', $this->show($boy, $call)['gifts']);
    }

    public function test_can_send_follows_the_cheapest_active_gift_and_an_empty_catalog_blocks_both_sides(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $this->assertTrue($this->show($boy, $call)['gift_options']['can_send']);
        $this->assertTrue($this->show($girl, $call)['gift_options']['can_request']);

        // Only a 500-coin gift is left: 300 sendable is below it.
        Gift::query()->where('code', '!=', 'crown')->update(['is_active' => false]);
        $options = $this->show($boy, $call)['gift_options'];
        $this->assertFalse($options['can_send']);
        $this->assertSame(300, $options['max_sendable']);
        $this->assertSame(['can_send', 'max_sendable', 'reserve_coins', 'limit', 'daily_remaining', 'pair_remaining', 'resets_at'], array_keys($options));

        Gift::query()->update(['is_active' => false]);
        $this->assertFalse($this->show($boy, $call)['gift_options']['can_send']);
        $this->assertFalse($this->show($girl, $call)['gift_options']['can_request']);
        $this->ask($girl, $call, 1)->assertStatus(422);
    }

    public function test_a_stale_manual_maximum_revision_has_no_effect(): void
    {
        [$boy, , $call] = $this->ongoing();
        app(CoinRevenueSettingsService::class)->record('gifts.manual_max_coins', 'call_gifts', 60, 'integer', now(), true, AdminUser::query()->create(['name' => 'A', 'email' => 'a@example.test', 'password' => bcrypt('x')])->id, 'old setting');
        $crown = Gift::query()->where('code', 'ring')->firstOrFail();

        $this->send($boy, $call, $crown->id)->assertOk()->assertJsonPath('data.gift.coins', 100);
        $this->assertSame(300, $this->coinBalance($boy));
    }

    public function test_the_gift_errors_carry_a_machine_readable_code(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $rose = Gift::query()->where('code', 'rose')->firstOrFail();
        $crown = Gift::query()->where('code', 'crown')->firstOrFail();

        $this->send($boy, $call, 999999)->assertStatus(422)->assertJsonPath('code', 'gift_unknown');
        $this->ask($girl, $call, 999999)->assertStatus(422)->assertJsonPath('code', 'gift_unknown');
        $this->send($boy, $call, $rose->id, self::KEY, ['expected_coins' => 4])->assertStatus(409)->assertJsonPath('code', 'gift_price_changed');
        $this->send($boy, $call, $crown->id)->assertStatus(422)->assertJsonPath('code', 'gift_not_enough_coins')->assertJsonPath('max_sendable', 300);

        config(['call_gifts.daily_cap_per_sender_coins' => 1, 'call_gifts.daily_cap_per_pair_coins' => 1]);
        $this->send($boy, $call, $rose->id, self::KEY_2)->assertStatus(422)->assertJsonPath('code', 'gift_daily_cap_reached')->assertJsonPath('limit', 'daily_cap');
    }

    public function test_the_mobile_surface_serves_the_new_bodies(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $rose = Gift::query()->where('code', 'rose')->firstOrFail();

        $this->actingAs($girl)->postJson("/api/mobile/v1/calls/{$call->id}/gift-requests", ['gift_id' => $rose->id])->assertOk()->assertJsonPath('data.gift_request.name', 'Rose');
        $this->actingAs($boy)->postJson("/api/mobile/v1/calls/{$call->id}/gifts", ['gift_id' => $rose->id, 'idempotency_key' => self::KEY_2, 'expected_coins' => 5])->assertOk();
    }
}
