<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\ChatMessageAllowanceGrant;
use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\SpotlightBooking;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\ChatMessagingService;
use App\Services\Payments\DisputeSettlementService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\FinancialMySqlHarness;
use Tests\TestCase;

/** Independent connections prove that a charge waits for an uncommitted dispute and then obeys its pause. */
final class FinancialMySqlDisputeSpendingTest extends TestCase
{
    use FinancialMySqlContention;
    use FinancialMySqlHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFinancialMySqlHarness();
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => 'synthetic-secret', 'webhook_secret' => 'synthetic-webhook-secret',
            'base_url' => 'https://api.razorpay.com/v1', 'enabled' => true, 'mode' => 'test', 'currency' => 'INR',
            'platforms' => ['website' => true, 'android' => false, 'ios' => false],
        ]]);
    }

    protected function tearDown(): void
    {
        $this->tearDownFinancialMySqlContention();
        parent::tearDown();
    }

    public static function spendingOperations(): array
    {
        $cases = [];
        foreach (['chat-send' => 'validation:coins', 'chat-send-first' => 'ok', 'chat-buy' => 'validation:coins', 'spotlight-book' => 'validation:wallet'] as $operation => $expected) {
            $cases[$operation] = [$operation, $expected, false];
            $cases[$operation.' with existing snapshot'] = [$operation, $expected, true];
        }

        return $cases;
    }

    #[DataProvider('spendingOperations')]
    public function test_dispute_pause_committed_before_waiting_charge_prevents_spending(string $operation, string $expected, bool $outerSnapshot): void
    {
        if ($outerSnapshot) {
            $this->assertSame('REPEATABLE-READ', strtoupper((string) DB::selectOne('SELECT @@transaction_isolation AS isolation')->isolation));
        }
        $plan = $this->plan(chatLimit: 2, chatCoins: 40);
        $buyer = $this->boy(500);
        $host = $this->girl($plan->id);
        $conversation = ChatConversation::query()->findOrFail((int) app(ChatMessagingService::class)->open($buyer, $host->id)['id']);
        $purchase = $this->paidPurchase($buyer);
        $date = collect(range(20, 80))->map(fn (int $days): string => now('UTC')->addDays($days)->toDateString())
            ->first(fn (string $candidate): bool => ! DB::table('spotlight_slots')->where('spotlight_date', $candidate)->where('gender_category', 'boy')->where('status', 'reserved')->exists());
        $this->assertNotNull($date, 'The never-reset synthetic MySQL database needs an available Spotlight date.');
        // Packs are paid by their completing message. 'chat-send' sends that message (one left in an open unpaid pack);
        // 'chat-send-first' is a non-completing send, which needs no coins and so is allowed under a pause.
        $openPack = null;
        if ($operation === 'chat-send') {
            $openPack = ChatMessageAllowanceGrant::query()->create([
                'conversation_id' => $conversation->id, 'host_user_id' => $host->id, 'host_call_plan_id' => $plan->id,
                'grant_type' => 'extension', 'plan_name_snapshot' => $plan->name,
                'plan_snapshot' => ['id' => $plan->id, 'name' => $plan->name, 'chat_message_limit' => 2, 'chat_coins_per_package' => 40, 'commission_percentage' => (string) $plan->commission_percentage],
                'messages_granted' => 2, 'messages_used' => 1, 'coins_charged' => 0, 'price_coins' => 40, 'paid_at' => null,
                'idempotency_key' => 'open-pack-'.bin2hex(random_bytes(6)),
            ]);
        }
        $key = 'pause-spend-'.bin2hex(random_bytes(8));
        $payload = match ($operation) {
            'chat-send', 'chat-send-first' => ['conversation_id' => $conversation->id, 'sender_id' => $buyer->id, 'body' => 'Synthetic message', 'key' => $key],
            'chat-buy' => ['conversation_id' => $conversation->id, 'buyer_id' => $buyer->id, 'key' => $key],
            'spotlight-book' => ['buyer_id' => $buyer->id, 'date' => $date, 'key' => $key],
        };
        $payload['outer_snapshot'] = $outerSnapshot;
        $workerOperation = $operation === 'chat-send-first' ? 'chat-send' : $operation;
        $run = $this->launch([[$workerOperation, $payload]], label: 'dispute-before-'.$workerOperation);
        $this->waitParked($run);

        DB::beginTransaction();
        try {
            $this->assertSame('dispute_recorded', app(DisputeSettlementService::class)->apply('disp_'.bin2hex(random_bytes(6)), $purchase->provider_payment_id, 'open'));
            $this->release($run);
            $this->waitBlocked($run, 1);
            $this->assertTrue($this->running($run, 0));
            DB::commit();
            $result = $this->finish($run, [0]);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }

        $this->assertSame([$expected], $result['results']);
        $this->assertNotNull($buyer->fresh()->coin_spending_paused_at);
        $this->assertSame(500, (int) WalletAccount::query()->where('user_id', $buyer->id)->where('asset_type', 'coins')->value('balance_units'));
        $this->assertSame(0, WalletLedgerEntry::query()->whereIn('wallet_account_id', WalletAccount::query()->where('user_id', $buyer->id)->select('id'))->where('direction', 'debit')->count());
        $sentFirst = $operation === 'chat-send-first';
        $this->assertSame($sentFirst ? 1 : 0, ChatMessage::query()->where('conversation_id', $conversation->id)->count());
        // 'chat-send': only the pre-made open pack remains, still unpaid and one message short. 'chat-send-first': a new unpaid pack.
        $this->assertSame($operation === 'chat-send' || $sentFirst ? 1 : 0, ChatMessageAllowanceGrant::query()->where('conversation_id', $conversation->id)->count());
        if ($openPack !== null) {
            $fresh = $openPack->fresh();
            $this->assertSame(1, (int) $fresh->messages_used);
            $this->assertNull($fresh->paid_at);
        }
        $this->assertSame(0, SpotlightBooking::query()->where('user_id', $buyer->id)->count());
        $this->assertSame(0, DB::table('spotlight_slots')->where('spotlight_date', $date)->where('gender_category', 'boy')->where('status', 'reserved')->count());
    }

    private function paidPurchase(User $buyer): CoinPurchase
    {
        $suffix = bin2hex(random_bytes(6));
        $package = CoinPackage::query()->create([
            'code' => 'FIN'.strtoupper($suffix), 'name' => 'Synthetic', 'coin_amount' => 100, 'bonus_coins' => 0,
            'price_minor' => 2000, 'currency_code' => 'INR', 'is_active' => true, 'display_order' => 999,
        ]);

        return CoinPurchase::query()->forceCreate([
            'user_id' => $buyer->id, 'coin_package_id' => $package->id, 'package_name' => $package->name,
            'package_code' => $package->code, 'coin_amount' => 100, 'bonus_coins' => 0, 'total_coins' => 100,
            'amount_minor' => 2000, 'currency' => 'INR', 'idempotency_key' => 'rzp-pause-'.$suffix,
            'provider' => 'razorpay', 'provider_order_id' => 'order_'.$suffix, 'provider_payment_id' => 'pay_'.$suffix,
            'mode' => 'test', 'platform' => 'website', 'status' => CoinPurchase::PAID, 'paid_at' => now()->subMinutes(5),
        ]);
    }
}
