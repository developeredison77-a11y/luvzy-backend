<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChatConversation;
use App\Models\HostCallPlan;
use App\Models\User;
use App\Services\Wallet\MemberWalletService;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** A girl who turns chat off keeps her past chats readable for both sides; nobody can send, buy or start new chats. */
final class ChatOffReadOnlyTest extends TestCase
{
    use RefreshDatabase;

    private HostCallPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed(HostCallPlanSeeder::class);
        $this->plan = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $this->plan->forceFill(['chat_message_limit' => 20, 'chat_coins_per_package' => 10, 'commission_percentage' => '30.00', 'is_active' => true])->save();
        DB::table('coin_revenue_setting_revisions')->insert([
            'setting_key' => 'coin.inr_per_coin', 'category' => 'coin_economy', 'setting_value' => '0.200000', 'data_type' => 'decimal',
            'effective_from' => now()->subMinute(), 'is_active' => true, 'updated_by_admin_id' => null, 'change_reason' => 'Test coin value.', 'created_at' => now(),
        ]);
    }

    public function test_both_sides_can_read_a_conversation_after_the_girl_turns_chat_off(): void
    {
        [$boy, $girl, $c] = $this->chatWithHistory();
        $girl->forceFill(['chat_enabled' => false])->save();

        foreach ([$boy, $girl] as $viewer) {
            Sanctum::actingAs($viewer);
            $this->getJson('/api/v1/chat/conversations')->assertOk()->assertJsonPath('data.0.id', $c)->assertJsonCount(1, 'data');
            $this->getJson("/api/v1/chat/conversations/{$c}/messages")->assertOk()->assertJsonCount(3, 'data');
        }

        Sanctum::actingAs($boy);
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()
            ->assertJsonPath('data.messaging.can_send', false)
            ->assertJsonPath('data.messaging.chat_off', 'by_them')
            ->assertJsonPath('data.messaging.extension', null)
            ->assertJsonPath('data.messaging.package', null);

        Sanctum::actingAs($girl);
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()
            ->assertJsonPath('data.messaging.can_send', false)
            ->assertJsonPath('data.messaging.chat_off', 'by_me');
    }

    public function test_unread_messages_can_still_be_marked_read(): void
    {
        [$boy, $girl, $c] = $this->chatWithHistory();
        $girl->forceFill(['chat_enabled' => false])->save();

        Sanctum::actingAs($girl);
        $this->getJson('/api/v1/chat/unread-count')->assertOk()->assertJsonPath('unread_count', 1);
        $this->patchJson("/api/v1/chat/conversations/{$c}/read", [])->assertOk();
        $this->getJson('/api/v1/chat/unread-count')->assertOk()->assertJsonPath('unread_count', 0);
    }

    public function test_nobody_can_send_or_buy_and_nothing_moves(): void
    {
        [$boy, $girl, $c] = $this->chatWithHistory();
        $girl->forceFill(['chat_enabled' => false])->save();
        $before = $this->snapshot();

        $this->send($boy, $c, 'off-boy-send-0000001')->assertForbidden()
            ->assertJsonPath('message', 'This member has turned chat off. You can still read your past messages.');
        $this->send($girl, $c, 'off-girl-send-000001')->assertForbidden()
            ->assertJsonPath('message', 'You turned chat off. Turn it on in Settings to send messages.');

        Sanctum::actingAs($boy);
        $this->postJson("/api/v1/chat/conversations/{$c}/extensions", ['idempotency_key' => 'off-boy-buy-0000001'])->assertForbidden();

        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_stale_in_memory_girl_cannot_send_after_the_database_says_chat_is_off(): void
    {
        [, $girl, $c] = $this->chatWithHistory();
        $loaded = User::query()->with('profile')->findOrFail($girl->id);
        $this->assertTrue((bool) $loaded->chat_enabled);
        // Chat goes off behind the loaded model's back (no model event, so the copy in memory still says on).
        DB::table('users')->where('id', $girl->id)->update(['chat_enabled' => false]);
        $this->assertTrue((bool) $loaded->chat_enabled);
        $before = $this->snapshot();

        $this->send($loaded, $c, 'stale-girl-send-0001')->assertForbidden()
            ->assertJsonPath('message', 'You turned chat off. Turn it on in Settings to send messages.');

        $this->assertSame($before, $this->snapshot());
    }

    public function test_buying_is_forbidden_not_422_even_with_messages_remaining(): void
    {
        [$boy, $girl, $c] = $this->chatWithHistory();
        $this->assertGreaterThan(0, (int) DB::table('chat_message_allowance_grants')->selectRaw('SUM(messages_granted - messages_used) as r')->value('r'));
        $girl->forceFill(['chat_enabled' => false])->save();

        Sanctum::actingAs($boy);
        $this->postJson("/api/v1/chat/conversations/{$c}/extensions", ['idempotency_key' => 'off-boy-buy-0000002'])->assertForbidden();
    }

    public function test_new_conversations_are_refused_but_existing_pairs_open_read_only(): void
    {
        [$boy, $girl, $c] = $this->chatWithHistory();
        $girl->forceFill(['chat_enabled' => false])->save();
        $other = $this->member('boy', 'Kiran');

        Sanctum::actingAs($boy);
        $this->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])->assertOk()
            ->assertJsonPath('data.id', $c)->assertJsonPath('data.messaging.chat_off', 'by_them');
        Sanctum::actingAs($girl);
        $this->postJson('/api/v1/chat/conversations', ['participant_id' => $boy->id])->assertOk()
            ->assertJsonPath('data.id', $c)->assertJsonPath('data.messaging.chat_off', 'by_me');

        Sanctum::actingAs($other);
        $this->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])->assertForbidden();
        $this->assertSame(0, ChatConversation::query()->where('boy_user_id', $other->id)->count());
        Sanctum::actingAs($girl);
        $this->postJson('/api/v1/chat/conversations', ['participant_id' => $other->id])->assertForbidden();
        $this->assertSame(0, ChatConversation::query()->where('boy_user_id', $other->id)->count());
    }

    public function test_chat_off_girl_opening_a_new_conversation_gets_the_you_turned_off_message(): void
    {
        [, $girl] = $this->chatWithHistory();
        $girl->forceFill(['chat_enabled' => false])->save();
        $other = $this->member('boy', 'Ravi');

        Sanctum::actingAs($girl);
        $this->postJson('/api/v1/chat/conversations', ['participant_id' => $other->id])->assertForbidden()
            ->assertJsonPath('message', 'You turned chat off. Turn it on in Settings to send messages.');
        Sanctum::actingAs($other);
        $this->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])->assertForbidden()
            ->assertJsonPath('message', 'This member has turned chat off. You can still read your past messages.');
        $this->assertSame(0, ChatConversation::query()->where('boy_user_id', $other->id)->count());
    }

    public function test_retry_of_a_send_that_completed_before_chat_went_off_returns_the_original(): void
    {
        [$boy, $girl, $c] = $this->chatWithHistory();
        $originalId = (int) DB::table('chat_messages')->where('sender_id', $boy->id)->where('idempotency_key', 'history-boy-0000002')->value('id');
        $girl->forceFill(['chat_enabled' => false])->save();
        $before = $this->snapshot();

        $this->send($boy, $c, 'history-boy-0000002')->assertSuccessful()->assertJsonPath('data.id', $originalId);
        $this->assertSame($before, $this->snapshot());
        // A new key is still refused.
        $this->send($boy, $c, 'history-boy-0000099')->assertForbidden();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_turning_chat_back_on_resumes_the_old_pack_without_a_new_charge(): void
    {
        [$boy, $girl, $c] = $this->chatWithHistory();
        $girl->forceFill(['chat_enabled' => false])->save();
        $before = $this->snapshot();

        $girl->forceFill(['chat_enabled' => true])->save();
        $this->send($boy, $c, 'back-on-send-0000001')->assertCreated();

        $after = $this->snapshot();
        $this->assertSame($before['grants'], $after['grants']);
        $this->assertSame($before['ledger'], $after['ledger']);
        $this->assertSame($before['wallets'], $after['wallets']);
        $this->assertSame($before['used'] + 1, $after['used']);
    }

    public function test_unavailable_members_stay_hidden_and_blocked(): void
    {
        [$boy, $girl, $c] = $this->chatWithHistory();

        $girl->forceFill(['chat_enabled' => false, 'is_verified' => false])->save();
        Sanctum::actingAs($boy);
        $this->getJson('/api/v1/chat/conversations')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertForbidden();

        $girl->forceFill(['is_verified' => true, 'status' => 'suspended'])->save();
        $this->getJson('/api/v1/chat/conversations')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertForbidden();
    }

    public function test_a_blocked_pair_stays_hidden_when_chat_is_off(): void
    {
        [$boy, $girl, $c] = $this->chatWithHistory();
        $girl->forceFill(['chat_enabled' => false])->save();
        DB::table('user_interactions')->insert(['user_id' => $girl->id, 'target_user_id' => $boy->id, 'type' => 'block', 'created_at' => now(), 'updated_at' => now()]);

        Sanctum::actingAs($boy);
        $this->getJson('/api/v1/chat/conversations')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertForbidden();
    }

    public function test_a_boy_with_chat_off_is_still_hidden_and_refused(): void
    {
        [$boy, $girl, $c] = $this->chatWithHistory();
        $boy->forceFill(['chat_enabled' => false])->save();

        Sanctum::actingAs($boy);
        $this->getJson('/api/v1/chat/conversations')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertForbidden();
        $this->send($boy, $c, 'boy-off-send-0000001')->assertForbidden();
        Sanctum::actingAs($girl);
        $this->getJson('/api/v1/chat/conversations')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertForbidden();
    }

    /** @return array{0: User, 1: User, 2: int} boy with a part-used pack, girl, conversation id; girl has one unread reply */
    private function chatWithHistory(): array
    {
        $boy = $this->member('boy', 'Arjun');
        $girl = $this->member('girl', 'Meera', ['host_call_plan_id' => $this->plan->id, 'is_paid_host' => true]);
        app(MemberWalletService::class)->coinWallet($boy)->forceFill(['balance_units' => 100])->save();
        Sanctum::actingAs($boy);
        $c = (int) $this->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])->assertOk()->json('data.id');
        $this->send($boy, $c, 'history-boy-0000001')->assertCreated();
        $this->send($girl, $c, 'history-girl-000001')->assertCreated();
        $this->send($boy, $c, 'history-boy-0000002')->assertCreated();
        // Two messages from the boy are on the girl's side, one from her on the boy's: mark the boy's side read.
        Sanctum::actingAs($boy);
        $this->patchJson("/api/v1/chat/conversations/{$c}/read", [])->assertOk();
        DB::table('chat_messages')->where('sender_id', $boy->id)->where('idempotency_key', 'history-boy-0000001')->update(['read_at' => now(), 'delivered_at' => now()]);

        return [$boy, $girl, $c];
    }

    /** @return array{grants: int, used: int, ledger: int, wallets: string, messages: int} */
    private function snapshot(): array
    {
        return [
            'grants' => DB::table('chat_message_allowance_grants')->count(),
            'used' => (int) DB::table('chat_message_allowance_grants')->sum('messages_used'),
            'ledger' => DB::table('wallet_ledger_entries')->count(),
            'wallets' => DB::table('wallet_accounts')->orderBy('id')->pluck('balance_units', 'id')->toJson(),
            'messages' => DB::table('chat_messages')->count(),
        ];
    }

    private function send(User $from, int $c, string $key)
    {
        Sanctum::actingAs($from);

        return $this->postJson("/api/v1/chat/conversations/{$c}/messages", ['body' => 'Hello there', 'idempotency_key' => $key]);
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
