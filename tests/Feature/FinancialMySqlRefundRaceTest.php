<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\ChatConversation;
use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\CoinPurchaseRefund;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\ChatMessagingService;
use App\Services\Payments\RazorpayWebhookProcessor;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\FinancialMySqlHarness;
use Tests\Feature\Concerns\FinancialMySqlLedger;
use Tests\TestCase;

/**
 * Admin refund holds and the refund settlement paths on a real MySQL database (separate PHP processes, Http::fake instead
 * of Razorpay). Run only against an explicitly provisioned, migrated, synthetic local MySQL database (see FinancialMySqlHarness).
 */
final class FinancialMySqlRefundRaceTest extends TestCase
{
    use FinancialMySqlHarness;
    use FinancialMySqlLedger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFinancialMySqlHarness();
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => 'mysql_race_key_secret', 'webhook_secret' => 'mysql_race_webhook_secret',
            'business_name' => 'Luvzy', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5,
            'enabled' => true, 'mode' => 'test', 'currency' => 'INR', 'platforms' => ['website' => true, 'android' => false, 'ios' => false],
            'order_expiry_minutes' => 1440,
        ]]);
    }

    // ---- 5. admin refund request (coin hold) vs a spend on a nearly empty wallet ------------------------------------------

    public function test_refund_hold_racing_a_call_minute_holds_at_most_the_balance_at_lock(): void
    {
        $plan = $this->plan(videoRate: 40);
        $boy = $this->boy(40);
        $girl = $this->girl($plan->id);
        [$purchase] = $this->creditedPurchase($boy);
        // Seed the call after the credit: a credit sweeps the caller's ongoing billable call.
        $call = $this->ongoingCall($boy, $girl, answeredAgoSec: 70, chargedMinutes: 1);
        $this->assertSame(110, $this->balanceOf($boy));
        $admin = $this->admin('finance-manager');

        $results = $this->race([
            ['rzp-refund-request', $this->refundRequest($admin, $purchase)],
            ['call-settle', ['call_id' => $call->id]],
        ]);

        $this->assertMatchesRegularExpression('/\Aok:\d+:new\z/', $results[0], json_encode($results));
        $refund = CoinPurchaseRefund::query()->where('coin_purchase_id', $purchase->id)->sole();
        $this->assertSame('ok:'.$refund->id.':new', $results[0]);
        $this->assertSame(CoinPurchaseRefund::REQUESTED, $refund->status);
        $held = (int) $refund->coins_held;
        $fresh = $call->fresh();
        if ($held === 110) {
            // Refund first: the hold took the whole balance, so the minute could not be charged and the call ended.
            $this->assertSame('ok:ended:1', $results[1]);
            $this->assertSame('insufficient_balance', $fresh->end_reason);
            $this->assertSame(1, (int) $fresh->billed_minutes);
        } else {
            // Minute first: 40 coins were spent, so only 70 remained to hold.
            $this->assertSame(70, $held);
            $this->assertSame('ok:ongoing:2', $results[1]);
            $this->assertSame(2, (int) $fresh->billed_minutes);
        }
        $this->assertSame(0, $this->balanceOf($boy));
        $this->assertSingleHold($boy, $purchase, $refund, $held);
        $this->assertSame(1, $this->ledgerCount($boy, ['idempotency_key' => "call:{$call->id}:minute:1"]));
        $this->assertSame(1, CoinPurchaseRefund::query()->where('coin_purchase_id', $purchase->id)->count());
        $this->assertConserved($boy, 40);
    }

    public function test_refund_hold_racing_a_chat_pack_completion_holds_at_most_the_balance_at_lock(): void
    {
        $plan = $this->plan(chatLimit: 1, chatCoins: 110);
        $boy = $this->boy();
        $girl = $this->girl($plan->id);
        $conversation = ChatConversation::query()->findOrFail((int) app(ChatMessagingService::class)->open($boy, $girl->id)['id']);
        [$purchase] = $this->creditedPurchase($boy);
        $this->assertSame(110, $this->balanceOf($boy));
        $admin = $this->admin('finance-manager');

        $results = $this->race([
            ['rzp-refund-request', $this->refundRequest($admin, $purchase)],
            ['chat-send', ['conversation_id' => $conversation->id, 'sender_id' => $boy->id, 'body' => 'hello', 'key' => 'rr-'.bin2hex(random_bytes(6))]],
        ]);

        $this->assertMatchesRegularExpression('/\Aok:\d+:new\z/', $results[0], json_encode($results));
        $refund = CoinPurchaseRefund::query()->where('coin_purchase_id', $purchase->id)->sole();
        $held = (int) $refund->coins_held;
        if ($held === 110) {
            $this->assertSame('http:409', $results[1], 'The held coins cannot fund the pack.');
        } else {
            // The pack was paid first: nothing was left to hold.
            $this->assertSame(0, $held);
            $this->assertSame('ok', $results[1]);
        }
        $this->assertSame(0, $this->balanceOf($boy));
        $this->assertSame(110, $this->ledgerSum($boy, ['direction' => 'debit']), 'The 110 coins left the wallet exactly once, by the hold or by the pack.');
        $this->assertSingleHold($boy, $purchase, $refund, $held);
        $this->assertConserved($boy, 0);
    }

    // ---- 6. refund.processed webhook vs reconciliation's auto-fail of an unconfirmed refund -------------------------------------

    public function test_processed_webhook_racing_the_unconfirmed_refund_auto_fail_nets_the_ledger_once(): void
    {
        $boy = $this->boy();
        [$purchase, $paymentId] = $this->creditedPurchase($boy);
        $admin = $this->admin('finance-manager');
        // A request whose gateway answer was lost: still `creating`, no Razorpay id, older than the 24 h threshold, hold already taken.
        $refund = CoinPurchaseRefund::query()->forceCreate([
            'coin_purchase_id' => $purchase->id, 'admin_user_id' => $admin->id, 'idempotency_key' => 'lost-'.bin2hex(random_bytes(6)),
            'amount_minor' => 2000, 'reason' => 'Lost answer', 'status' => CoinPurchaseRefund::CREATING, 'coins_held' => 110,
            'created_at' => now()->subHours(48), 'updated_at' => now()->subHours(48),
        ]);
        $holdKey = 'coin-purchase:'.$purchase->id.':refund-hold:'.$refund->id;
        $wallets = app(MemberWalletService::class);
        $wallets->debit($wallets->coinWallet($boy->id), 110, $holdKey, 'coin_purchase_refund', (string) $purchase->id, 'Hold');
        $this->assertSame(0, $this->balanceOf($boy));
        $refundId = 'rfnd_'.bin2hex(random_bytes(6));

        $results = $this->race([
            ['rzp-webhook', $this->gateway($purchase, $paymentId) + ['event_id' => $this->eventId(), 'body' => $this->refundBody($purchase, $paymentId, $refundId, $refund->id)]],
            ['refund-fail-unconfirmed', ['refund_id' => $refund->id, 'hours' => 24]],
        ]);

        $this->assertSame('ok:refunded', $results[0]);
        $failFirst = $results[1] === 'ok:refund_failed';
        $this->assertTrue($failFirst || $results[1] === 'ok:ignored_not_stuck', json_encode($results));
        $key = fn (string $suffix): int => WalletLedgerEntry::query()->where('idempotency_key', $suffix)->count();
        $releaseKey = $holdKey.':release';
        $clawKey = 'coin-purchase:'.$purchase->id.':refund:'.$refundId;
        $this->assertSame(1, $key($holdKey), 'The hold was taken once.');
        $purchase = $purchase->fresh();
        $refund = $refund->fresh();
        $this->assertSame(CoinPurchase::REFUNDED, $purchase->status);
        $this->assertSame(110, (int) $purchase->coins_clawed_back);
        $this->assertSame(0, (int) $purchase->clawback_shortfall);
        $this->assertSame([$refundId], $purchase->applied_refund_ids);
        $this->assertSame(CoinPurchaseRefund::PROCESSED, $refund->status);
        $this->assertNotNull($refund->hold_released_at);
        if ($failFirst) {
            // Documented processed-after-failed path: the hold was released, then the full amount was clawed back again.
            $this->assertSame(1, $key($releaseKey));
            $this->assertSame(1, $key($clawKey));
        } else {
            // Processed first: the hold itself became the clawback; the late auto-fail did nothing.
            $this->assertSame(0, $key($releaseKey));
            $this->assertSame(0, $key($clawKey));
        }
        $this->assertSame(0, $this->balanceOf($boy));
        $debits = $this->ledgerSum($boy, ['direction' => 'debit']);
        $releases = $this->ledgerSum($boy, ['reference_type' => 'coin_purchase_refund_release']);
        $this->assertSame(110, $debits - $releases, 'Net coins removed equal the purchase coins exactly once.');
        $this->assertConserved($boy, 0);
    }

    // ---- helpers ------------------------------------------------------------------------------------------------------------

    /** @return array{0: CoinPurchase, 1: string} a purchase credited through the real webhook path (balance = 110) */
    private function creditedPurchase(User $user): array
    {
        $suffix = bin2hex(random_bytes(6));
        $package = CoinPackage::query()->create([
            'code' => 'FIN'.strtoupper(bin2hex(random_bytes(5))), 'name' => 'Starter', 'coin_amount' => 100, 'bonus_coins' => 10, 'price_minor' => 2000,
            'currency_code' => 'INR', 'is_active' => true, 'display_order' => 999,
        ]);
        $purchase = CoinPurchase::query()->forceCreate([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => 100, 'bonus_coins' => 10, 'total_coins' => 110, 'amount_minor' => 2000, 'currency' => 'INR',
            'idempotency_key' => 'rzp-seed-'.$suffix, 'provider' => 'razorpay', 'provider_order_id' => 'order_'.$suffix,
            'mode' => 'test', 'platform' => 'website', 'status' => CoinPurchase::CREATED,
        ]);
        $paymentId = 'pay_'.$suffix;
        Http::fake();
        $payment = ['entity' => ['id' => $paymentId, 'order_id' => $purchase->provider_order_id, 'amount' => 2000, 'currency' => 'INR', 'status' => 'captured']];
        $this->assertSame('credited', app(RazorpayWebhookProcessor::class)->process($this->eventId(), ['event' => 'payment.captured', 'payload' => ['payment' => $payment]]));
        $purchase = $purchase->fresh();
        $this->assertSame(CoinPurchase::PAID, $purchase->status);

        return [$purchase, $paymentId];
    }

    /** @return array<string, mixed> */
    private function refundRequest(AdminUser $admin, CoinPurchase $purchase): array
    {
        return ['admin_id' => $admin->id, 'purchase_id' => $purchase->id, 'amount_minor' => 2000, 'reason' => 'Race refund',
            'key' => 'refund-'.bin2hex(random_bytes(8)), 'provider_refund_id' => 'rfnd_'.bin2hex(random_bytes(6))];
    }

    private function assertSingleHold(User $boy, CoinPurchase $purchase, CoinPurchaseRefund $refund, int $held): void
    {
        $holdKey = 'coin-purchase:'.$purchase->id.':refund-hold:'.$refund->id;
        $this->assertSame($held > 0 ? 1 : 0, WalletLedgerEntry::query()->where('idempotency_key', $holdKey)->count());
        $this->assertSame($held, $this->ledgerSum($boy, ['idempotency_key' => $holdKey]));
        $this->assertSame(0, WalletLedgerEntry::query()->where('idempotency_key', $holdKey.':release')->count());
    }

    /** @return array<string, mixed> */
    private function gateway(CoinPurchase $purchase, string $paymentId): array
    {
        return ['purchase_id' => $purchase->id, 'payment_id' => $paymentId, 'order_id' => (string) $purchase->provider_order_id, 'amount' => 2000, 'payment_status' => 'captured'];
    }

    private function eventId(): string
    {
        return 'evt_'.bin2hex(random_bytes(8));
    }

    /** @return array<string, mixed> */
    private function refundBody(CoinPurchase $purchase, string $paymentId, string $refundId, int $localRefundId): array
    {
        return ['event' => 'refund.processed', 'payload' => [
            'refund' => ['entity' => ['id' => $refundId, 'payment_id' => $paymentId, 'amount' => 2000, 'currency' => 'INR', 'status' => 'processed', 'notes' => ['local_refund_id' => (string) $localRefundId]]],
            'payment' => ['entity' => ['id' => $paymentId, 'order_id' => $purchase->provider_order_id, 'amount' => 2000, 'currency' => 'INR', 'status' => 'refunded']],
        ]];
    }
}
