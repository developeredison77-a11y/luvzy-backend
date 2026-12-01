<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\DisputeSettlementService;
use App\Services\Payments\RefundSettlementService;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\TestCase;

final class RazorpayHostProtectionAtomicityTest extends TestCase
{
    use AdminFinanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => 'synthetic-secret', 'webhook_secret' => 'synthetic-webhook-secret',
            'base_url' => 'https://api.razorpay.com/v1', 'enabled' => true, 'mode' => 'test', 'currency' => 'INR',
            'platforms' => ['website' => true, 'android' => false, 'ios' => false],
        ]]);
    }

    public function test_failed_refund_host_hold_is_recovered_without_a_second_clawback(): void
    {
        $buyer = $this->member('Buyer', '+919000000001');
        $host = $this->member('Host', '+919000000002');
        $purchase = $this->purchase($buyer, ['mode' => 'test', 'paid_at' => now()->subMinutes(5)]);
        $this->callSession($buyer, $host, ['created_at' => now()->subMinutes(3)]);
        $this->spend($buyer, 100, 'refund-test-spend');
        $this->failNextUserUpdate('earnings_held_at');

        try {
            app(RefundSettlementService::class)->applyProcessedRefund($purchase, 'rfnd_atomic', 2000);
            $this->fail('The injected host hold failure should propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Injected host protection failure', $exception->getMessage());
        }

        app(RefundSettlementService::class)->applyProcessedRefund($purchase->fresh(), 'rfnd_atomic', 2000);
        $this->assertNotNull($host->fresh()->earnings_held_at);
        $this->assertSame(2000, $purchase->fresh()->refunded_minor);
        $this->assertSame(100, $purchase->fresh()->clawback_shortfall);
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id.':refund:rfnd_atomic')->count());
        $this->assertSame(0, (int) WalletAccount::query()->where('user_id', $buyer->id)->where('asset_type', 'coins')->value('balance_units'));
    }

    public function test_failed_dispute_host_hold_is_recovered_by_unchanged_sweep_and_admin_release_stays_released(): void
    {
        $buyer = $this->member('Buyer', '+919000000011');
        $host = $this->member('Host', '+919000000012');
        $purchase = $this->purchase($buyer, ['mode' => 'test', 'paid_at' => now()->subMinutes(5)]);
        $this->callSession($buyer, $host, ['created_at' => now()->subMinutes(3)]);
        $this->failNextUserUpdate('earnings_held_at');
        $service = app(DisputeSettlementService::class);

        try {
            $service->apply('disp_atomic', $purchase->provider_payment_id, 'open', true);
            $this->fail('The injected host hold failure should propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Injected host protection failure', $exception->getMessage());
        }

        $service->apply('disp_atomic', $purchase->provider_payment_id, 'open', true);
        $this->assertNotNull($buyer->fresh()->coin_spending_paused_at);
        $this->assertNotNull($host->fresh()->earnings_held_at);
        $buyer->forceFill(['coin_spending_paused_at' => null, 'coin_spending_pause_reason' => null])->save();
        $host->forceFill(['earnings_held_at' => null, 'earnings_hold_reason' => null])->save();
        $service->apply('disp_atomic', $purchase->provider_payment_id, 'open', true);
        $this->assertNull($buyer->fresh()->coin_spending_paused_at);
        $this->assertNull($host->fresh()->earnings_held_at);
    }

    public function test_failed_dispute_spending_pause_is_recovered_by_unchanged_sweep(): void
    {
        $buyer = $this->member('Buyer', '+919000000031');
        $host = $this->member('Host', '+919000000032');
        $purchase = $this->purchase($buyer, ['mode' => 'test', 'paid_at' => now()->subMinutes(5)]);
        $this->callSession($buyer, $host, ['created_at' => now()->subMinutes(3)]);
        $this->failNextUserUpdate('coin_spending_paused_at');
        $service = app(DisputeSettlementService::class);

        try {
            $service->apply('disp_pause_atomic', $purchase->provider_payment_id, 'open', true);
            $this->fail('The injected spending pause failure should propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Injected host protection failure', $exception->getMessage());
        }

        $service->apply('disp_pause_atomic', $purchase->provider_payment_id, 'open', true);
        $this->assertNotNull($buyer->fresh()->coin_spending_paused_at);
        $this->assertNotNull($host->fresh()->earnings_held_at);
    }

    public function test_refunded_recharge_holds_host_of_preexisting_call_billed_after_purchase(): void
    {
        [$buyer, $host, $other, $purchase] = $this->rechargeDuringCall();

        app(RefundSettlementService::class)->applyProcessedRefund($purchase, 'rfnd_during_call', 2000);

        $this->assertGreaterThan(0, $purchase->fresh()->clawback_shortfall);
        $this->assertNotNull($host->fresh()->earnings_held_at);
        $this->assertNull($other->fresh()->earnings_held_at);
    }

    public function test_disputed_recharge_holds_host_of_preexisting_call_billed_after_purchase(): void
    {
        [$buyer, $host, $other, $purchase] = $this->rechargeDuringCall();

        app(DisputeSettlementService::class)->apply('disp_during_call', $purchase->provider_payment_id, 'open', true);

        $this->assertNotNull($buyer->fresh()->coin_spending_paused_at);
        $this->assertNotNull($host->fresh()->earnings_held_at);
        $this->assertNull($other->fresh()->earnings_held_at);
    }

    private function rechargeDuringCall(): array
    {
        $buyer = $this->member('Buyer', '+919000000021');
        $host = $this->member('Host', '+919000000022');
        $other = $this->member('Unrelated host', '+919000000023');
        $call = $this->callSession($buyer, $host, ['created_at' => now()->subMinutes(10)]);
        $purchase = $this->purchase($buyer, ['mode' => 'test', 'paid_at' => now()->subMinutes(5)]);
        $this->spend($buyer, 100, 'call:'.$call->id.':minute:2', 'call_minute', (string) $call->id);

        return [$buyer, $host, $other, $purchase];
    }

    private function spend($buyer, int $coins, string $key, string $type = 'synthetic_spend', string $reference = '1'): void
    {
        $wallets = app(MemberWalletService::class);
        $wallets->debit($wallets->coinWallet($buyer), $coins, $key, $type, $reference, 'Synthetic spending');
    }

    private function failNextUserUpdate(string $column): void
    {
        $armed = true;
        DB::connection()->beforeExecuting(static function (string $sql) use (&$armed, $column): void {
            if ($armed && str_starts_with(strtolower($sql), 'update "users"') && str_contains($sql, $column)) {
                $armed = false;
                throw new RuntimeException('Injected host protection failure');
            }
        });
    }
}
