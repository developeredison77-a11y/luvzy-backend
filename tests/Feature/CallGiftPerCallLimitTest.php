<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\CallGift;
use App\Models\CallGiftRequest;
use App\Models\CallSession;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\Admin\CoinRevenueSettingsService;
use App\Services\Calls\GiftCallLimitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** At most 50 gifts per call session (admin-editable), on top of the balance reserve. There is no daily coin cap. */
final class CallGiftPerCallLimitTest extends TestCase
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
    private function ongoing(): array
    {
        $boy = $this->boy(6000);
        $girl = $this->girl();

        return [$boy, $girl, $this->answeredCall($boy, $girl)];
    }

    /** Gift rows written straight to the table (1 coin each): only the count matters for the limit, which reads the call row counter. */
    private function seedGifts(CallSession $call, int $count, int $offset = 0): void
    {
        for ($i = $offset + 1; $i <= $offset + $count; $i++) {
            CallGift::query()->create([
                'call_session_id' => $call->id,
                'sender_user_id' => $call->caller_id,
                'recipient_user_id' => $call->callee_id,
                'coins' => 1,
                'gift_name' => 'Seed',
                'host_paise' => 0,
                'idempotency_key' => sprintf('seed-key-%08d', $i),
            ]);
        }
        CallSession::query()->whereKey($call->id)->increment('gift_count', $count);
    }

    private function send(User $as, CallSession $call, string $key = self::KEY)
    {
        return $this->actingAs($as)->postJson("/api/v1/calls/{$call->id}/gifts", ['gift_id' => $this->giftFor(10)->id, 'idempotency_key' => $key]);
    }

    private function show(User $as, CallSession $call): array
    {
        return $this->actingAs($as)->getJson("/api/v1/calls/{$call->id}")->assertOk()->json('data.call');
    }

    private function pendingRequest(User $girl, CallSession $call): int
    {
        $id = (int) $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/gift-requests", ['gift_id' => $this->giftFor(10)->id])->assertOk()->json('data.gift_request.id');
        $this->travel(2)->seconds();
        CallSession::query()->whereKey($call->id)->update(['caller_last_seen_at' => now(), 'callee_last_seen_at' => now()]);

        return $id;
    }

    public function test_the_fiftieth_gift_succeeds_and_the_fifty_first_is_refused_without_any_debit(): void
    {
        [$boy, , $call] = $this->ongoing();
        $this->seedGifts($call, 49);

        $this->send($boy, $call)->assertOk();
        $balance = $this->coinBalance($boy);
        $ledger = WalletLedgerEntry::query()->count();

        $this->send($boy, $call, self::KEY_2)->assertStatus(422)
            ->assertJsonPath('code', 'gift_call_limit_reached')
            ->assertJsonPath('limit', 'call_cap')
            ->assertJsonPath('max_gifts', 50)
            ->assertJsonPath('gifts_sent', 50)
            ->assertJsonPath('message', 'This call has reached its limit of 50 gifts.')
            ->assertJsonPath('errors.gift_id.0', 'This call has reached its limit of 50 gifts.');
        $this->assertSame($balance, $this->coinBalance($boy));
        $this->assertSame($ledger, WalletLedgerEntry::query()->count());
        $this->assertSame(50, CallGift::query()->where('call_session_id', $call->id)->count());
    }

    public function test_each_sent_gift_bumps_the_call_counter_and_the_limit_reads_it(): void
    {
        [$boy, , $call] = $this->ongoing();
        $this->send($boy, $call)->assertOk();
        $this->assertSame(1, (int) $call->fresh()->gift_count);

        // A refused gift leaves the counter alone; the limit follows the column, not a count over call_gifts.
        CallSession::query()->whereKey($call->id)->update(['gift_count' => 50]);
        $this->send($boy, $call, self::KEY_2)->assertStatus(422)->assertJsonPath('gifts_sent', 50);
        $this->assertSame(50, (int) $call->fresh()->gift_count);
        $this->assertSame(1, CallGift::query()->where('call_session_id', $call->id)->count());
    }

    public function test_an_accepted_request_counts_toward_the_limit(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $this->seedGifts($call, 48);
        $id = $this->pendingRequest($girl, $call);

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$id}/accept", ['idempotency_key' => self::KEY])->assertOk();
        $this->assertSame(49, CallGift::query()->where('call_session_id', $call->id)->count());
        $this->send($boy, $call, self::KEY_2)->assertOk();
        $this->send($boy, $call, 'gift-key-0000003')->assertStatus(422)->assertJsonPath('code', 'gift_call_limit_reached');
    }

    public function test_accepting_a_pending_request_at_the_limit_is_refused(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $this->seedGifts($call, 48);
        $id = $this->pendingRequest($girl, $call);
        $this->send($boy, $call)->assertOk();
        $this->assertSame(49, CallGift::query()->where('call_session_id', $call->id)->count());
        $this->seedGifts($call, 1, 48);
        $balance = $this->coinBalance($boy);

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$id}/accept", ['idempotency_key' => self::KEY_2])
            ->assertStatus(422)->assertJsonPath('limit', 'call_cap');
        $this->assertSame($balance, $this->coinBalance($boy));
    }

    public function test_a_replay_at_the_limit_returns_the_original_gift(): void
    {
        [$boy, , $call] = $this->ongoing();
        $this->seedGifts($call, 49);
        $first = $this->send($boy, $call)->assertOk();
        $balance = $this->coinBalance($boy);

        $replay = $this->send($boy, $call)->assertOk();
        $this->assertSame($first->json('data'), $replay->json('data'));
        $this->assertSame($balance, $this->coinBalance($boy));
        $this->assertSame(50, CallGift::query()->where('call_session_id', $call->id)->count());
    }

    public function test_the_host_cannot_request_a_gift_at_the_limit(): void
    {
        [, $girl, $call] = $this->ongoing();
        $this->seedGifts($call, 50);

        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/gift-requests", ['gift_id' => $this->giftFor(10)->id])
            ->assertStatus(422)->assertJsonPath('code', 'gift_call_limit_reached');
        $this->assertSame(0, CallGiftRequest::query()->count());
    }

    public function test_the_payload_reports_the_remaining_gifts_and_the_call_cap(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $this->giftFor(10);
        $this->seedGifts($call, 10);

        $options = $this->show($boy, $call)['gift_options'];
        $this->assertSame(40, $options['call_gifts_remaining']);
        $this->assertTrue($options['can_send']);
        $this->assertNotSame('call_cap', $options['limit']);
        $this->assertTrue($this->show($girl, $call)['gift_options']['can_request']);

        $this->seedGifts($call, 40, 10);
        $options = $this->show($boy, $call)['gift_options'];
        $this->assertSame(0, $options['call_gifts_remaining']);
        $this->assertFalse($options['can_send']);
        $this->assertSame('call_cap', $options['limit']);
        $this->assertSame(50, $options['call_gift_limit']);
        $hostOptions = $this->show($girl, $call)['gift_options'];
        $this->assertFalse($hostOptions['can_request']);
        $this->assertSame(0, $hostOptions['call_gifts_remaining']);
        $this->assertSame(50, $hostOptions['call_gift_limit']);
    }

    public function test_one_boy_can_gift_more_than_2000_coins_to_one_host_in_a_day_across_calls(): void
    {
        $boy = $this->boy(10000);
        $girl = $this->girl();
        $gift = $this->giftFor(1500);
        foreach ([1, 2, 3] as $n) {
            $call = $this->answeredCall($boy, $girl, key: sprintf('call-key-%06d', $n));
            $this->send($boy, $call, sprintf('gift-key-%07d', $n))->assertOk();
            $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gifts", ['gift_id' => $gift->id, 'idempotency_key' => sprintf('gift-big-%07d', $n)])->assertOk();
            $this->assertNotSame('call_cap', $this->show($boy, $call)['gift_options']['limit']);
            CallSession::query()->whereKey($call->id)->update(['status' => CallSession::STATUS_ENDED, 'ended_at' => now()]);
        }

        $this->assertSame(3 * 1510, (int) CallGift::query()->where('sender_user_id', $boy->id)->sum('coins'));
        $this->assertSame(6, CallGift::query()->where('sender_user_id', $boy->id)->count());
        // Call billing (first minute) also debits, so the balance is the start minus gifts minus the per-minute charges.
        $this->assertLessThanOrEqual(10000 - 3 * 1510, $this->coinBalance($boy));
    }

    public function test_an_admin_change_of_the_limit_applies_at_once(): void
    {
        [$boy, , $call] = $this->ongoing();
        $admin = AdminUser::query()->create(['name' => 'Cap Admin', 'email' => 'caps@example.test', 'password' => Hash::make('correct-horse-battery-staple')]);
        $this->seedGifts($call, 3);
        $this->send($boy, $call)->assertOk();

        app(CoinRevenueSettingsService::class)->record(GiftCallLimitService::KEY_PER_CALL, GiftCallLimitService::CATEGORY, 4, 'integer', now(), true, $admin->id, 'test');
        $this->send($boy, $call, self::KEY_2)->assertStatus(422)->assertJsonPath('max_gifts', 4)->assertJsonPath('gifts_sent', 4);

        app(CoinRevenueSettingsService::class)->record(GiftCallLimitService::KEY_PER_CALL, GiftCallLimitService::CATEGORY, 5, 'integer', now()->addSecond(), true, $admin->id, 'test');
        $this->travel(2)->seconds();
        $this->send($boy, $call, self::KEY_2)->assertOk();
    }
}
