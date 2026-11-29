<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Models\HostCallPlan;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\Wallet\MemberWalletService;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Chat money flow: the boy pays coins for message packs, a paid host earns her plan share, nothing moves at 0 coins. */
final class ChatCoinFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_pack_takes_the_boys_coins_and_pays_the_girl_and_at_zero_coins_nothing_moves(): void
    {
        // Many purchases in one minute here; the real route allows 6 a minute.
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->coinValue('0.200000');
        [$boy, $girl, $conversation] = $this->chat(boyCoins: 25);

        // The 2 free messages, then the limit.
        $this->send($boy, $conversation, 'free-0001')->assertCreated();
        $this->send($boy, $conversation, 'free-0002')->assertCreated();
        $this->send($boy, $conversation, 'blocked-0001')->assertStatus(409)->assertJsonPath('message', 'You have reached your message limit with this host.');

        // Pack 1: 10 coins off him; 10 x INR 0.20 x 30% = INR 0.60 = 60 paise to her.
        $this->buy($boy, $conversation, 'pack-0001')->assertOk()->assertJsonPath('data.messaging.remaining', 2);
        $this->assertSame([15, 60], $this->balances($boy, $girl));
        // Retrying the same purchase (network retry) charges nothing more.
        $this->buy($boy, $conversation, 'pack-0001')->assertOk();
        $this->assertSame([15, 60], $this->balances($boy, $girl));

        $this->send($boy, $conversation, 'paid-0001')->assertCreated();
        // A pack cannot be bought while messages are left.
        $this->buy($boy, $conversation, 'pack-early')->assertUnprocessable()->assertJsonValidationErrors('messages');
        $this->send($boy, $conversation, 'paid-0002')->assertCreated();

        // Pack 2.
        $this->buy($boy, $conversation, 'pack-0002')->assertOk();
        $this->assertSame([5, 120], $this->balances($boy, $girl));
        $this->send($boy, $conversation, 'paid-0003')->assertCreated();
        $this->send($boy, $conversation, 'paid-0004')->assertCreated();

        // 5 coins left, pack costs 10: refused, nothing charged or credited, still cannot send.
        $this->buy($boy, $conversation, 'pack-0003')->assertUnprocessable()->assertJsonPath('errors.coins.0', 'Not enough coins. You need 10 coins and have 5.');
        $this->assertSame([5, 120], $this->balances($boy, $girl));
        $this->send($boy, $conversation, 'blocked-0002')->assertStatus(409);
        Sanctum::actingAs($boy);
        $this->getJson("/api/v1/chat/conversations/{$conversation}")->assertOk()
            ->assertJsonPath('data.messaging.limit_reached', true)->assertJsonPath('data.messaging.remaining', 0)
            ->assertJsonPath('data.messaging.extension.coins', 10)->assertJsonPath('data.messaging.wallet_balance', 5);

        // She can always still write to him, free.
        $this->send($girl, $conversation, 'girl-0001')->assertCreated();
        $this->assertSame(2, DB::table('wallet_ledger_entries')->where('reference_type', 'chat_message_allowance')->where('direction', 'debit')->count());
        $this->assertSame(2, DB::table('wallet_ledger_entries')->where('reference_type', 'chat_extension_earning')->where('direction', 'credit')->count());
    }

    public function test_with_zero_coins_the_boy_cannot_buy_and_nothing_is_recorded(): void
    {
        $this->coinValue('0.200000');
        [$boy, $girl, $conversation] = $this->chat(boyCoins: 0);
        $this->send($boy, $conversation, 'free-0001')->assertCreated();
        $this->send($boy, $conversation, 'free-0002')->assertCreated();

        $this->buy($boy, $conversation, 'pack-0001')->assertUnprocessable()->assertJsonPath('errors.coins.0', 'Not enough coins. You need 10 coins and have 0.');

        $this->assertSame([0, 0], $this->balances($boy, $girl));
        $this->assertSame(0, DB::table('chat_message_allowance_grants')->where('grant_type', 'extension')->count());
        $this->assertSame(0, DB::table('wallet_ledger_entries')->count());
    }

    public function test_without_a_saved_coin_value_the_girl_is_paid_at_the_coin_economy_default(): void
    {
        // Nothing saved in Admin → Coin economy: the INR 0.20 per coin the page shows is used, never INR 0.
        [$boy, $girl, $conversation] = $this->chat(boyCoins: 25);
        $this->send($boy, $conversation, 'free-0001')->assertCreated();
        $this->send($boy, $conversation, 'free-0002')->assertCreated();

        $this->buy($boy, $conversation, 'pack-0001')->assertOk();

        $this->assertSame([15, 60], $this->balances($boy, $girl));
    }

    public function test_a_saved_coin_value_changes_what_the_girl_earns(): void
    {
        $this->coinValue('0.500000');
        [$boy, $girl, $conversation] = $this->chat(boyCoins: 25);
        $this->send($boy, $conversation, 'free-0001')->assertCreated();
        $this->send($boy, $conversation, 'free-0002')->assertCreated();

        $this->buy($boy, $conversation, 'pack-0001')->assertOk();

        // 10 coins x INR 0.50 x 30% = INR 1.50.
        $this->assertSame([15, 150], $this->balances($boy, $girl));
    }

    public function test_a_pack_purchase_refreshes_chat_wallet_and_earnings_for_both_participants(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->coinValue('0.200000');
        [$boy, $girl, $conversation] = $this->chat(boyCoins: 25);
        $this->send($boy, $conversation, 'free-0001')->assertCreated();
        $this->send($boy, $conversation, 'free-0002')->assertCreated();

        Event::fake([MemberPageUpdated::class]);
        $this->buy($boy, $conversation, 'pack-0001')->assertOk();

        $events = Event::dispatched(MemberPageUpdated::class)->map(static fn (array $arguments): MemberPageUpdated => $arguments[0]);
        foreach ([$boy, $girl] as $member) {
            $this->assertTrue(
                $events->contains(static fn (MemberPageUpdated $event): bool => $event->userId === $member->id && $event->resources === ['chat', 'wallet', 'earnings']),
                "User {$member->id} did not get a ['chat','wallet','earnings'] event.",
            );
        }
        $this->assertFalse($events->contains(static fn (MemberPageUpdated $event): bool => in_array('home', $event->resources, true) && in_array('chat', $event->resources, true)));
    }

    /** @return array{0: User, 1: User, 2: int} */
    private function chat(int $boyCoins): array
    {
        $this->seed(HostCallPlanSeeder::class);
        $plan = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $plan->forceFill(['chat_message_limit' => 2, 'chat_coins_per_package' => 10, 'commission_percentage' => '30.00', 'is_active' => true])->save();
        $boy = $this->member('boy', 'Arjun');
        $girl = $this->member('girl', 'Meera', ['host_call_plan_id' => $plan->id, 'is_paid_host' => true]);
        $wallet = app(MemberWalletService::class)->coinWallet($boy);
        $wallet->forceFill(['balance_units' => $boyCoins])->save();
        Sanctum::actingAs($boy);
        $conversation = (int) $this->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])->assertOk()->json('data.id');

        return [$boy, $girl, $conversation];
    }

    private function send(User $from, int $conversation, string $key)
    {
        Sanctum::actingAs($from);

        return $this->postJson("/api/v1/chat/conversations/{$conversation}/messages", ['body' => 'Hello there', 'idempotency_key' => 'coin-flow-'.$key]);
    }

    private function buy(User $boy, int $conversation, string $key)
    {
        Sanctum::actingAs($boy);

        return $this->postJson("/api/v1/chat/conversations/{$conversation}/extensions", ['idempotency_key' => 'coin-flow-'.$key]);
    }

    /** @return array{0: int, 1: int} boy's coins, girl's earnings in paise */
    private function balances(User $boy, User $girl): array
    {
        return [
            (int) WalletAccount::query()->where('user_id', $boy->id)->where('asset_type', 'coins')->value('balance_units'),
            (int) (WalletAccount::query()->where('user_id', $girl->id)->where('asset_type', 'earnings')->value('balance_units') ?? 0),
        ];
    }

    private function coinValue(string $inrPerCoin): void
    {
        DB::table('coin_revenue_setting_revisions')->insert([
            'setting_key' => 'coin.inr_per_coin', 'category' => 'coin_economy', 'setting_value' => $inrPerCoin, 'data_type' => 'decimal',
            'effective_from' => now()->subMinute(), 'is_active' => true, 'updated_by_admin_id' => null, 'change_reason' => 'Test coin value.', 'created_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $extra */
    private function member(string $type, string $name, array $extra = []): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['name' => $name]);
        $user->forceFill(['status' => 'active', 'is_verified' => true, 'presence_status' => 'online', 'chat_enabled' => true, ...$extra])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);

        return $user->refresh();
    }
}
