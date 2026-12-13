<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\CallGift;
use App\Models\CallSession;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\Admin\CoinRevenueSettingsService;
use App\Services\Calls\GiftDailyCapService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/**
 * Daily gift caps. Defaults: 2000 coins per sender per IST day, 1000 to one recipient. The fixtures freeze time at
 * 12:00 IST (06:30 UTC), so the next IST midnight is 2026-11-19 18:30 UTC.
 */
final class CallGiftDailyCapTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private const KEY = 'gift-key-0000001';

    private const KEY_2 = 'gift-key-0000002';

    private const KEY_3 = 'gift-key-0000003';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
    }

    /** @return array{0:User,1:User,2:CallSession} */
    private function ongoing(int $coins = 6000, string $key = 'call-key-000001'): array
    {
        $boy = $this->boy($coins);
        $girl = $this->girl();

        return [$boy, $girl, $this->answeredCall($boy, $girl, 'video', $key)];
    }

    private function send(User $as, CallSession $call, int $coins, string $key = self::KEY)
    {
        return $this->actingAs($as)->postJson("/api/v1/calls/{$call->id}/gifts", ['coins' => $coins, 'idempotency_key' => $key]);
    }

    private function show(User $as, CallSession $call): array
    {
        return $this->actingAs($as)->getJson("/api/v1/calls/{$call->id}")->assertOk()->json('data.call');
    }

    private function seen(CallSession $call): void
    {
        CallSession::query()->whereKey($call->id)->update(['caller_last_seen_at' => now(), 'callee_last_seen_at' => now()]);
    }

    private function admin(): AdminUser
    {
        return AdminUser::query()->create(['name' => 'Cap Admin', 'email' => 'caps@example.test', 'password' => Hash::make('correct-horse-battery-staple')]);
    }

    /** A request must be on screen for a second before it can be accepted. */
    private function pendingRequest(User $girl, CallSession $call, int $coins): int
    {
        $id = (int) $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/gift-requests", ['coins' => $coins])->assertOk()->json('data.gift_request.id');
        $this->travel(2)->seconds();
        $this->seen($call);

        return $id;
    }

    public function test_the_defaults_are_2000_per_sender_and_1000_per_pair(): void
    {
        $this->assertSame(['sender' => 2000, 'pair' => 1000], app(GiftDailyCapService::class)->caps());
        $this->assertSame('Asia/Kolkata', config('call_gifts.daily_cap_timezone'));
    }

    public function test_an_exact_fit_is_allowed_and_one_coin_over_is_refused_without_any_write(): void
    {
        [$boy, , $call] = $this->ongoing();

        $this->send($boy, $call, 600)->assertOk();
        $this->send($boy, $call, 400, self::KEY_2)->assertOk();

        $balance = $this->coinBalance($boy);
        $ledger = WalletLedgerEntry::query()->count();
        $this->send($boy, $call, 50, self::KEY_3)->assertStatus(422)->assertJsonPath('limit', 'pair_cap');
        $this->assertSame(2, CallGift::query()->count());
        $this->assertSame($balance, $this->coinBalance($boy));
        $this->assertSame($ledger, WalletLedgerEntry::query()->count());
    }

    public function test_one_coin_over_the_pair_cap_is_refused_with_no_ledger_or_wallet_change(): void
    {
        [$boy, , $call] = $this->ongoing();
        $balance = $this->coinBalance($boy);
        $ledger = WalletLedgerEntry::query()->count();

        $this->send($boy, $call, 1001)->assertStatus(422);

        $this->assertSame(0, CallGift::query()->count());
        $this->assertSame($balance, $this->coinBalance($boy));
        $this->assertSame($ledger, WalletLedgerEntry::query()->count());
        $this->send($boy, $call, 1000)->assertOk();
    }

    public function test_the_422_body_has_the_cap_fields(): void
    {
        [$boy, , $call] = $this->ongoing();
        $this->send($boy, $call, 700)->assertOk();

        $response = $this->send($boy, $call, 400, self::KEY_2)->assertStatus(422)
            ->assertJsonPath('limit', 'pair_cap')
            ->assertJsonPath('cap_coins', 1000)
            ->assertJsonPath('remaining_coins', 300)
            ->assertJsonPath('min_coins', 50)
            ->assertJsonPath('max_sendable', 300)
            ->assertJsonPath('resets_at', '2026-11-19T18:30:00+00:00')
            ->assertJsonPath('message', 'You can send up to 300 more coins to this person today.')
            ->assertJsonPath('errors.coins.0', 'You can send up to 300 more coins to this person today.');
        // The app's error handler adds a generic `toast` key to every error body.
        $this->assertSame(
            ['message', 'errors', 'limit', 'cap_coins', 'remaining_coins', 'min_coins', 'max_sendable', 'resets_at'],
            array_slice(array_keys($response->json()), 0, 8),
        );
        $this->assertArrayNotHasKey('balance', $response->json());
    }

    public function test_the_daily_cap_body_names_the_sender_cap(): void
    {
        config(['call_gifts.daily_cap_per_sender_coins' => 500, 'call_gifts.daily_cap_per_pair_coins' => 1000]);
        [$boy, , $call] = $this->ongoing();
        $this->send($boy, $call, 450)->assertOk();

        $this->send($boy, $call, 100, self::KEY_2)->assertStatus(422)
            ->assertJsonPath('limit', 'daily_cap')
            ->assertJsonPath('cap_coins', 500)
            ->assertJsonPath('remaining_coins', 50)
            ->assertJsonPath('max_sendable', 50)
            ->assertJsonPath('message', 'You can send up to 50 more coins in gifts today.');
    }

    public function test_accepting_a_request_is_checked_against_the_caps_too(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $this->send($boy, $call, 800)->assertOk();
        $id = $this->pendingRequest($girl, $call, 500);
        $balance = $this->coinBalance($boy);

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$id}/accept", ['idempotency_key' => self::KEY_2])
            ->assertStatus(422)->assertJsonPath('limit', 'pair_cap')->assertJsonPath('remaining_coins', 200)->assertJsonPath('max_sendable', 200);
        $this->assertSame($balance, $this->coinBalance($boy));

        // Below the cap, with a different amount, the same request is accepted.
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$id}/accept", ['coins' => 200, 'idempotency_key' => self::KEY_3])
            ->assertOk()->assertJsonPath('data.gift.coins', 200);
    }

    public function test_the_host_can_still_request_above_the_caps_and_sees_no_cap_fields(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $this->send($boy, $call, 1000)->assertOk();

        $created = $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/gift-requests", ['coins' => 5000])->assertOk();
        $this->assertSame(5000, $created->json('data.gift_request.coins'));
        $this->assertCapFieldsAbsent($created->getContent());

        $view = $this->actingAs($girl)->getJson("/api/v1/calls/{$call->id}")->assertOk();
        $this->assertCapFieldsAbsent($view->getContent());
        $this->assertSame(['can_request', 'min_coins', 'max_coins', 'packages', 'manual_max', 'cooldown_until'], array_keys($view->json('data.call.gift_options')));

        $below = $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/gift-requests", ['coins' => 49])->assertStatus(422);
        $this->assertCapFieldsAbsent($below->getContent());
    }

    private function assertCapFieldsAbsent(string $json): void
    {
        foreach (['daily_remaining', 'pair_remaining', 'resets_at', 'cap_coins', 'remaining_coins', '"limit"'] as $needle) {
            $this->assertStringNotContainsString($needle, $json);
        }
    }

    public function test_the_ist_day_boundary_splits_the_days(): void
    {
        // 18:30 UTC is IST midnight. Start the call just before it.
        $this->travelTo(Carbon::parse('2026-11-19 18:28:30', 'UTC'));
        [$boy, , $call] = $this->ongoing();

        $this->travelTo(Carbon::parse('2026-11-19 18:29:00', 'UTC'));
        $this->seen($call);
        $this->send($boy, $call, 1000)->assertOk();
        $this->send($boy, $call, 50, self::KEY_2)->assertStatus(422)->assertJsonPath('resets_at', '2026-11-19T18:30:00+00:00');

        $this->travelTo(Carbon::parse('2026-11-19 18:31:00', 'UTC'));
        $this->seen($call);
        $this->send($boy, $call, 1000, self::KEY_3)->assertOk();
        $this->assertSame(2, CallGift::query()->count());

        $options = $this->show($boy, $call)['gift_options'];
        $this->assertSame(1000, $options['daily_remaining']);
        $this->assertSame('2026-11-20T18:30:00+00:00', $options['resets_at']);
    }

    public function test_pair_b_is_unaffected_by_gifts_to_pair_a_and_the_daily_total_spans_both(): void
    {
        config(['call_gifts.daily_cap_per_sender_coins' => 2000, 'call_gifts.daily_cap_per_pair_coins' => 1000]);
        [$boy, , $callA] = $this->ongoing();
        $this->send($boy, $callA, 1000)->assertOk();
        $this->send($boy, $callA, 50, self::KEY_2)->assertStatus(422)->assertJsonPath('limit', 'pair_cap')->assertJsonPath('remaining_coins', 0);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$callA->id}/end")->assertOk();

        $girlB = $this->girl();
        $callB = $this->answeredCall($boy, $girlB, 'video', 'call-key-000002');
        $options = $this->show($boy, $callB)['gift_options'];
        $this->assertSame(1000, $options['daily_remaining']);
        $this->assertSame(1000, $options['pair_remaining']);

        $this->send($boy, $callB, 1000, self::KEY_3)->assertOk();
        $this->assertSame(2000, (int) CallGift::query()->where('sender_user_id', $boy->id)->sum('coins'));

        // Both caps are now spent: the tie reports the daily cap.
        $this->send($boy, $callB, 50, 'gift-key-0000004')->assertStatus(422)->assertJsonPath('limit', 'daily_cap')->assertJsonPath('remaining_coins', 0);
    }

    public function test_the_daily_cap_binds_while_the_pair_still_has_room(): void
    {
        config(['call_gifts.daily_cap_per_sender_coins' => 2000, 'call_gifts.daily_cap_per_pair_coins' => 1500]);
        [$boy, , $callA] = $this->ongoing();
        $this->send($boy, $callA, 1500)->assertOk();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$callA->id}/end")->assertOk();

        $callB = $this->answeredCall($boy, $this->girl(), 'video', 'call-key-000002');
        $this->send($boy, $callB, 600, self::KEY_2)->assertStatus(422)
            ->assertJsonPath('limit', 'daily_cap')->assertJsonPath('cap_coins', 2000)->assertJsonPath('remaining_coins', 500);
        $this->send($boy, $callB, 500, self::KEY_2)->assertOk();
    }

    public function test_a_settings_revision_overrides_the_config_default_at_once(): void
    {
        [$boy, , $call] = $this->ongoing();
        $settings = app(CoinRevenueSettingsService::class);
        $admin = $this->admin();

        $settings->record(GiftDailyCapService::KEY_PAIR, GiftDailyCapService::CATEGORY, 300, 'integer', now(), true, $admin->id, 'Tighten the pair cap');
        $this->assertSame(['sender' => 2000, 'pair' => 300], app(GiftDailyCapService::class)->caps());
        $this->send($boy, $call, 301)->assertStatus(422)->assertJsonPath('cap_coins', 300)->assertJsonPath('limit', 'pair_cap');
        $this->send($boy, $call, 300)->assertOk();

        $settings->record(GiftDailyCapService::KEY_PAIR, GiftDailyCapService::CATEGORY, 1200, 'integer', now(), true, $admin->id, 'Loosen the pair cap');
        $this->send($boy, $call, 900, self::KEY_2)->assertOk();
    }

    public function test_a_replay_with_the_same_key_after_the_cap_is_reached_returns_the_original_gift(): void
    {
        [$boy, , $call] = $this->ongoing();
        $id = $this->send($boy, $call, 1000)->assertOk()->json('data.gift.id');
        $balance = $this->coinBalance($boy);

        $this->send($boy, $call, 1000)->assertOk()->assertJsonPath('data.gift.id', $id);
        $this->assertSame(1, CallGift::query()->count());
        $this->assertSame($balance, $this->coinBalance($boy));
        $this->send($boy, $call, 50, self::KEY_2)->assertStatus(422);
    }

    public function test_the_limit_is_paused(): void
    {
        [$boy, , $call] = $this->ongoing();
        $boy->forceFill(['coin_spending_paused_at' => now()])->save();

        $options = $this->show($boy, $call)['gift_options'];
        $this->assertSame('paused', $options['limit']);
        $this->assertSame(0, $options['max_sendable']);
        $this->assertFalse($options['can_send']);
        $this->assertSame(2000, $options['daily_remaining']);
        $this->assertSame(1000, $options['pair_remaining']);
    }

    public function test_the_limit_is_balance(): void
    {
        [$boy, , $call] = $this->ongoing(440);

        $options = $this->show($boy, $call)['gift_options'];
        $this->assertSame('balance', $options['limit']);
        $this->assertSame(300, $options['max_sendable']);
        $this->assertSame(2000, $options['daily_remaining']);
        $this->assertSame(1000, $options['pair_remaining']);
        $this->assertSame('2026-11-19T18:30:00+00:00', $options['resets_at']);
    }

    public function test_the_limit_is_daily_cap(): void
    {
        config(['call_gifts.daily_cap_per_sender_coins' => 400, 'call_gifts.daily_cap_per_pair_coins' => 1000]);
        [$boy, , $call] = $this->ongoing();

        $options = $this->show($boy, $call)['gift_options'];
        $this->assertSame('daily_cap', $options['limit']);
        $this->assertSame(400, $options['max_sendable']);
        $this->assertTrue($options['can_send']);
        $this->assertSame(400, $options['daily_remaining']);
        $this->assertSame(1000, $options['pair_remaining']);

        $this->send($boy, $call, 400)->assertOk();
        $after = $this->show($boy, $call)['gift_options'];
        $this->assertSame(0, $after['max_sendable']);
        $this->assertSame(0, $after['daily_remaining']);
        $this->assertFalse($after['can_send']);
    }

    public function test_the_limit_is_pair_cap(): void
    {
        config(['call_gifts.daily_cap_per_sender_coins' => 2000, 'call_gifts.daily_cap_per_pair_coins' => 300]);
        [$boy, , $call] = $this->ongoing();

        $options = $this->show($boy, $call)['gift_options'];
        $this->assertSame('pair_cap', $options['limit']);
        $this->assertSame(300, $options['max_sendable']);
        $this->assertSame(2000, $options['daily_remaining']);
        $this->assertSame(300, $options['pair_remaining']);
    }

    public function test_two_gifts_in_one_day_that_sum_exactly_to_the_daily_cap_pass_and_the_next_is_refused(): void
    {
        config(['call_gifts.daily_cap_per_sender_coins' => 1000, 'call_gifts.daily_cap_per_pair_coins' => 1000]);
        [$boy, , $call] = $this->ongoing();

        $this->send($boy, $call, 650)->assertOk();
        $this->send($boy, $call, 350, self::KEY_2)->assertOk();
        $this->assertSame(1000, (int) CallGift::query()->sum('coins'));
        $this->send($boy, $call, 50, self::KEY_3)->assertStatus(422)->assertJsonPath('limit', 'daily_cap')->assertJsonPath('remaining_coins', 0)
            ->assertJsonPath('max_sendable', 0)
            ->assertJsonPath('message', "You've reached today's gift limit. It resets at midnight IST.");
        $this->assertSame(2, CallGift::query()->count());
    }

    public function test_the_daily_cap_is_reached_across_three_girls(): void
    {
        [$boy, , $callA] = $this->ongoing(9000);
        $this->send($boy, $callA, 900)->assertOk();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$callA->id}/end")->assertOk();

        $callB = $this->answeredCall($boy, $this->girl(), 'video', 'call-key-000002');
        $this->send($boy, $callB, 900, self::KEY_2)->assertOk();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$callB->id}/end")->assertOk();

        $callC = $this->answeredCall($boy, $this->girl(), 'video', 'call-key-000003');
        $this->send($boy, $callC, 201, self::KEY_3)->assertStatus(422)
            ->assertJsonPath('limit', 'daily_cap')->assertJsonPath('remaining_coins', 200)->assertJsonPath('max_sendable', 200);
        $this->send($boy, $callC, 200, self::KEY_3)->assertOk();
        $this->assertSame(2000, (int) CallGift::query()->where('sender_user_id', $boy->id)->sum('coins'));
        $this->send($boy, $callC, 50, 'gift-key-0000004')->assertStatus(422)->assertJsonPath('limit', 'daily_cap');
    }

    public function test_the_daily_cap_resets_at_the_ist_midnight_too(): void
    {
        config(['call_gifts.daily_cap_per_sender_coins' => 500, 'call_gifts.daily_cap_per_pair_coins' => 500]);
        $this->travelTo(Carbon::parse('2026-11-19 18:28:30', 'UTC'));
        [$boy, , $call] = $this->ongoing();

        $this->travelTo(Carbon::parse('2026-11-19 18:29:59', 'UTC'));
        $this->seen($call);
        $this->send($boy, $call, 500)->assertOk();
        $this->send($boy, $call, 50, self::KEY_2)->assertStatus(422)->assertJsonPath('limit', 'daily_cap');

        $this->travelTo(Carbon::parse('2026-11-19 18:30:00', 'UTC'));
        $this->seen($call);
        $this->send($boy, $call, 500, self::KEY_3)->assertOk();
        $this->assertSame(1000, (int) CallGift::query()->sum('coins'));
    }

    public function test_after_an_admin_lowers_a_cap_below_todays_usage_nothing_is_sendable(): void
    {
        [$boy, , $call] = $this->ongoing();
        $this->send($boy, $call, 800)->assertOk();
        app(CoinRevenueSettingsService::class)->record(GiftDailyCapService::KEY_PAIR, GiftDailyCapService::CATEGORY, 500, 'integer', now(), true, $this->admin()->id, 'Lower below usage');

        $options = $this->show($boy, $call)['gift_options'];
        $this->assertSame('pair_cap', $options['limit']);
        $this->assertSame(0, $options['max_sendable']);
        $this->assertSame(0, $options['pair_remaining']);
        $this->assertFalse($options['can_send']);

        $this->send($boy, $call, 50, self::KEY_2)->assertStatus(422)
            ->assertJsonPath('limit', 'pair_cap')->assertJsonPath('cap_coins', 500)->assertJsonPath('remaining_coins', 0)->assertJsonPath('max_sendable', 0);
        $this->assertSame(1, CallGift::query()->count());
    }

    public function test_the_daily_cap_body_message_when_the_remaining_is_below_the_minimum(): void
    {
        [$boy, , $call] = $this->ongoing();
        $this->send($boy, $call, 980)->assertOk();

        // 20 left is below min_coins (50): the amount check passes at 50, the cap refuses with a sub-minimum remainder.
        $response = $this->send($boy, $call, 50, self::KEY_2)->assertStatus(422)
            ->assertJsonPath('limit', 'pair_cap')->assertJsonPath('remaining_coins', 20)->assertJsonPath('min_coins', 50);
        $this->assertSame(0, $response->json('max_sendable'));
        $this->assertSame("You've reached today's gift limit for this person. It resets at midnight IST.", $response->json('message'));
        $this->assertSame($response->json('message'), $response->json('errors.coins.0'));
    }

    public function test_the_callee_payload_has_no_cap_fields(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $this->send($boy, $call, 500)->assertOk();

        $view = $this->actingAs($girl)->getJson("/api/v1/calls/{$call->id}")->assertOk();
        $this->assertCapFieldsAbsent($view->getContent());
        $this->assertStringNotContainsString('max_sendable', $view->getContent());
    }
}
