<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\ChatMessageAllowanceGrant;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\ChatMessagingService;
use Tests\Feature\Concerns\FinancialMySqlHarness;
use Tests\TestCase;

/** Run only against an explicitly provisioned, migrated, synthetic local MySQL database. */
final class FinancialMySqlChatConcurrencyTest extends TestCase
{
    use FinancialMySqlHarness;

    public function test_chat_send_race_consumes_last_allowance_message_once(): void
    {
        // No coins: one message takes the prepaid leftover, the other opens a new unpaid pack (it needs no coins until it completes).
        [$boy, , $conversation] = $this->chat(20, 10, 0);
        $grant = $this->includedGrant($conversation);
        $grant->forceFill(['messages_used' => 19])->save();
        $ledgerBefore = $this->ledgerCount($boy->id);

        $results = $this->race([
            ['chat-send', ['conversation_id' => $conversation->id, 'sender_id' => $boy->id, 'body' => 'hello one', 'key' => 'k1-'.bin2hex(random_bytes(4))]],
            ['chat-send', ['conversation_id' => $conversation->id, 'sender_id' => $boy->id, 'body' => 'hello two', 'key' => 'k2-'.bin2hex(random_bytes(4))]],
        ]);

        $this->assertSame(['ok', 'ok'], $results);
        $this->assertSame(20, (int) $grant->fresh()->messages_used);
        $this->assertSame(2, ChatMessage::query()->where('conversation_id', $conversation->id)->count());
        $this->assertSame(2, ChatMessageAllowanceGrant::query()->where('conversation_id', $conversation->id)->count());
        $this->assertSame(0, $this->coins($boy->id));
        $this->assertSame($ledgerBefore, $this->ledgerCount($boy->id));
    }

    public function test_chat_send_race_with_no_prepaid_messages_opens_one_pack_and_charges_nothing(): void
    {
        // No grant yet: two different-key sends must share ONE new pack, and neither completes it, so nothing is debited.
        [$boy, , $conversation] = $this->chat(20, 10, 100);
        $ledgerBefore = $this->ledgerCount($boy->id);
        $debitsBefore = $this->debitCount($boy->id);

        $results = $this->race([
            ['chat-send', ['conversation_id' => $conversation->id, 'sender_id' => $boy->id, 'body' => 'hello one', 'key' => 'f1-'.bin2hex(random_bytes(4))]],
            ['chat-send', ['conversation_id' => $conversation->id, 'sender_id' => $boy->id, 'body' => 'hello two', 'key' => 'f2-'.bin2hex(random_bytes(4))]],
        ]);

        $this->assertSame(['ok', 'ok'], $results);
        $this->assertSame($debitsBefore, $this->debitCount($boy->id), 'No debit before the pack is complete.');
        $this->assertSame($ledgerBefore, $this->ledgerCount($boy->id));
        $this->assertSame(100, $this->coins($boy->id));
        $grants = ChatMessageAllowanceGrant::query()->where('conversation_id', $conversation->id)->get();
        $this->assertCount(1, $grants);
        $this->assertSame('extension', $grants->first()->grant_type);
        $this->assertSame(2, (int) $grants->first()->messages_used);
        $this->assertSame(2, ChatMessage::query()->where('conversation_id', $conversation->id)->count());
    }

    public function test_chat_completing_send_race_debits_the_pack_once(): void
    {
        // An open pack with 1 message left: the first send completes and pays it, the other opens the next pack.
        [$boy, $girl, $conversation] = $this->chat(20, 10, 100);
        $grant = $this->includedGrant($conversation);
        $grant->forceFill(['grant_type' => 'extension', 'paid_at' => null, 'price_coins' => 10, 'coins_charged' => 0, 'messages_used' => 19])->save();

        $results = $this->race([
            ['chat-send', ['conversation_id' => $conversation->id, 'sender_id' => $boy->id, 'body' => 'hello one', 'key' => 'c1-'.bin2hex(random_bytes(4))]],
            ['chat-send', ['conversation_id' => $conversation->id, 'sender_id' => $boy->id, 'body' => 'hello two', 'key' => 'c2-'.bin2hex(random_bytes(4))]],
        ]);

        $this->assertSame(['ok', 'ok'], $results);
        $this->assertSame(90, $this->coins($boy->id));
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'chat_message_allowance')->where('reference_id', (string) $grant->id)->where('direction', 'debit')->count());
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'chat_extension_earning')->where('reference_id', (string) $grant->id)->count());
        $this->assertSame(20, (int) $grant->fresh()->messages_used);
        $this->assertSame(2, ChatMessage::query()->where('conversation_id', $conversation->id)->count());
        $this->assertSame(2, ChatMessageAllowanceGrant::query()->where('conversation_id', $conversation->id)->count());
    }

    public function test_chat_send_same_key_race_creates_one_message(): void
    {
        [$boy, , $conversation] = $this->chat(20, 10, 100);
        $grant = $this->includedGrant($conversation);
        $grant->forceFill(['messages_used' => 19])->save();
        $payload = ['conversation_id' => $conversation->id, 'sender_id' => $boy->id, 'body' => 'same body', 'key' => 'same-'.bin2hex(random_bytes(4))];

        $results = $this->race([['chat-send', $payload], ['chat-send', $payload]]);

        $this->assertSame(['ok', 'ok'], $results);
        $this->assertSame(1, ChatMessage::query()->where('conversation_id', $conversation->id)->count());
        $this->assertSame(20, (int) $grant->fresh()->messages_used);
    }

    public function test_chat_extension_purchase_race_debits_once(): void
    {
        [$boy, $girl, $conversation] = $this->chat(20, 40, 60);
        $this->exhaust($conversation);

        $results = $this->race([
            ['chat-buy', ['conversation_id' => $conversation->id, 'buyer_id' => $boy->id, 'key' => 'b1-'.bin2hex(random_bytes(4))]],
            ['chat-buy', ['conversation_id' => $conversation->id, 'buyer_id' => $boy->id, 'key' => 'b2-'.bin2hex(random_bytes(4))]],
        ]);

        sort($results);
        $this->assertSame(['ok', 'validation:messages'], $results);
        $this->assertExtensionOnce($boy, $girl, $conversation, 20);
    }

    public function test_chat_extension_purchase_same_key_race_debits_once(): void
    {
        [$boy, $girl, $conversation] = $this->chat(20, 40, 60);
        $this->exhaust($conversation);
        $payload = ['conversation_id' => $conversation->id, 'buyer_id' => $boy->id, 'key' => 'same-'.bin2hex(random_bytes(4))];

        $results = $this->race([['chat-buy', $payload], ['chat-buy', $payload]]);

        $this->assertSame(['ok', 'ok'], $results);
        $this->assertExtensionOnce($boy, $girl, $conversation, 20);
    }

    public function test_call_minute_and_chat_pack_race_on_exhausting_wallet(): void
    {
        $plan = $this->plan(chatLimit: 20, chatCoins: 40, videoRate: 40);
        $boy = $this->boy(90);
        $girl = $this->girl($plan->id);
        $conversation = $this->openConversation($boy, $girl);
        $this->exhaust($conversation);
        $call = $this->ongoingCall($boy, $girl, answeredAgoSec: 70, chargedMinutes: 1);
        $this->assertSame(50, $this->coins($boy->id));
        $debitsBefore = $this->debitCount($boy->id);
        $earningsBefore = $this->coins($girl->id, 'earnings');

        $results = $this->race([
            ['call-settle', ['call_id' => $call->id]],
            ['chat-buy', ['conversation_id' => $conversation->id, 'buyer_id' => $boy->id, 'key' => 'pack-'.bin2hex(random_bytes(4))]],
        ]);

        foreach ($results as $result) {
            $this->assertNotContains($result, ['deadlock', 'lock-timeout']);
        }
        $this->assertSame($debitsBefore + 1, $this->debitCount($boy->id), 'Exactly one new debit.');
        $this->assertSame(10, $this->coins($boy->id));

        $fresh = $call->fresh();
        $extensions = ChatMessageAllowanceGrant::query()->where('conversation_id', $conversation->id)->where('grant_type', 'extension')->count();
        if ($results[0] === 'ok:ongoing:2') {
            $this->assertSame('validation:coins', $results[1]);
            $this->assertSame(0, $extensions);
            $this->assertSame(2, (int) $fresh->billed_minutes);
            $this->assertSame(80, (int) $fresh->coins_charged);
        } else {
            $this->assertSame('ok', $results[1]);
            $this->assertSame(1, $extensions);
            $this->assertSame('ended', $fresh->status);
            $this->assertSame('insufficient_balance', $fresh->end_reason);
            $this->assertSame(1, (int) $fresh->billed_minutes);
            $this->assertSame($fresh->answered_at->addSeconds(60)->format('Y-m-d H:i:s'), $fresh->ended_at->format('Y-m-d H:i:s'));
        }
        // Either spend (40 coins, same 30% commission) earns the host the same paise, exactly once.
        $this->assertSame($this->expectedHostPaise(), $this->coins($girl->id, 'earnings') - $earningsBefore);
        $credited = (int) WalletLedgerEntry::query()
            ->whereIn('wallet_account_id', WalletAccount::query()->where('user_id', $girl->id)->where('asset_type', 'earnings')->pluck('id'))
            ->where('direction', 'credit')->sum('units');
        $this->assertSame($credited, $this->coins($girl->id, 'earnings'));
    }

    public function test_call_minute_and_auto_charging_chat_send_race_on_exhausting_wallet(): void
    {
        $plan = $this->plan(chatLimit: 1, chatCoins: 40, videoRate: 40);
        $boy = $this->boy(90);
        $girl = $this->girl($plan->id);
        $conversation = $this->openConversation($boy, $girl);
        $call = $this->ongoingCall($boy, $girl, answeredAgoSec: 70, chargedMinutes: 1);
        $this->assertSame(50, $this->coins($boy->id));
        $debitsBefore = $this->debitCount($boy->id);
        $earningsBefore = $this->coins($girl->id, 'earnings');

        $results = $this->race([
            ['call-settle', ['call_id' => $call->id]],
            ['chat-send', ['conversation_id' => $conversation->id, 'sender_id' => $boy->id, 'body' => 'hello', 'key' => 'mix-'.bin2hex(random_bytes(4))]],
        ]);

        foreach ($results as $result) {
            $this->assertNotContains($result, ['deadlock', 'lock-timeout']);
        }
        // 50 coins pay for one 40-coin spend only: the call minute or the one-message pack (its completing message), never both.
        $this->assertSame($debitsBefore + 1, $this->debitCount($boy->id), 'Exactly one new debit.');
        $this->assertSame(10, $this->coins($boy->id));
        $this->assertGreaterThanOrEqual(0, $this->coins($boy->id));

        $fresh = $call->fresh();
        $extensions = ChatMessageAllowanceGrant::query()->where('conversation_id', $conversation->id)->where('grant_type', 'extension')->count();
        $messages = ChatMessage::query()->where('conversation_id', $conversation->id)->count();
        if ($results[0] === 'ok:ongoing:2') {
            $this->assertSame('http:409', $results[1]);
            $this->assertSame(0, $extensions);
            $this->assertSame(0, $messages);
            $this->assertSame(2, (int) $fresh->billed_minutes);
            $this->assertSame(80, (int) $fresh->coins_charged);
        } else {
            $this->assertSame('ok', $results[1]);
            $this->assertSame(1, $extensions);
            $this->assertSame(1, $messages);
            $this->assertSame('ended', $fresh->status);
            $this->assertSame('insufficient_balance', $fresh->end_reason);
            $this->assertSame(1, (int) $fresh->billed_minutes);
        }
        // Either spend (40 coins, same 30% commission) earns the host the same paise, exactly once.
        $credited = (int) WalletLedgerEntry::query()
            ->whereIn('wallet_account_id', WalletAccount::query()->where('user_id', $girl->id)->where('asset_type', 'earnings')->pluck('id'))
            ->where('direction', 'credit')->sum('units');
        $this->assertSame($credited, $this->coins($girl->id, 'earnings'));
        $this->assertSame($this->expectedHostPaise(), $this->coins($girl->id, 'earnings') - $earningsBefore);
    }

    /** @return array{0: User, 1: User, 2: ChatConversation} */
    private function chat(int $limit, int $packCoins, int $boyCoins): array
    {
        $plan = $this->plan(chatLimit: $limit, chatCoins: $packCoins, videoRate: 40);
        $boy = $this->boy($boyCoins);
        $girl = $this->girl($plan->id);

        return [$boy, $girl, $this->openConversation($boy, $girl)];
    }

    private function openConversation(User $boy, User $girl): ChatConversation
    {
        $payload = app(ChatMessagingService::class)->open($boy, $girl->id);

        return ChatConversation::query()->findOrFail((int) $payload['id']);
    }

    /** Opening a chat no longer grants free messages; this recreates the leftover 'included' grant an older conversation may still hold. */
    private function includedGrant(ChatConversation $conversation): ChatMessageAllowanceGrant
    {
        $plan = $conversation->girl->hostCallPlan;

        return ChatMessageAllowanceGrant::query()->firstOrCreate(
            ['conversation_id' => $conversation->id, 'grant_type' => 'included'],
            [
                'host_user_id' => $conversation->girl_user_id,
                'host_call_plan_id' => $plan->id,
                'plan_name_snapshot' => $plan->name,
                'plan_snapshot' => ['id' => $plan->id, 'name' => $plan->name, 'chat_message_limit' => (int) $plan->chat_message_limit, 'chat_coins_per_package' => (int) $plan->chat_coins_per_package],
                'messages_granted' => (int) $plan->chat_message_limit,
                'messages_used' => 0,
                'coins_charged' => 0,
                'price_coins' => 0,
                'paid_at' => now(),
                'idempotency_key' => 'included-'.$conversation->id,
            ],
        );
    }

    private function exhaust(ChatConversation $conversation): void
    {
        $grant = $this->includedGrant($conversation);
        $grant->forceFill(['messages_used' => $grant->messages_granted])->save();
    }

    private function assertExtensionOnce(User $boy, User $girl, ChatConversation $conversation, int $balance): void
    {
        $this->assertSame($balance, $this->coins($boy->id));
        $grants = ChatMessageAllowanceGrant::query()->where('conversation_id', $conversation->id)->where('grant_type', 'extension')->get();
        $this->assertCount(1, $grants);
        $grantId = (string) $grants->first()->id;
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'chat_message_allowance')->where('reference_id', $grantId)->where('direction', 'debit')->count());
        $earnings = WalletLedgerEntry::query()->where('reference_type', 'chat_extension_earning')->where('reference_id', $grantId)->get();
        $this->assertCount(1, $earnings);
        $this->assertSame('credit', $earnings->first()->direction);
        $this->assertSame($this->expectedHostPaise(40), (int) $earnings->first()->units);
        $this->assertSame($this->expectedHostPaise(40), $this->coins($girl->id, 'earnings'));
    }

    private function coins(int $userId, string $type = 'coins'): int
    {
        return (int) WalletAccount::query()->where('user_id', $userId)->where('asset_type', $type)->value('balance_units');
    }

    private function ledgerCount(int $userId): int
    {
        return WalletLedgerEntry::query()->whereIn('wallet_account_id', WalletAccount::query()->where('user_id', $userId)->pluck('id'))->count();
    }

    private function debitCount(int $userId): int
    {
        return WalletLedgerEntry::query()->whereIn('wallet_account_id', WalletAccount::query()->where('user_id', $userId)->pluck('id'))->where('direction', 'debit')->count();
    }
}
