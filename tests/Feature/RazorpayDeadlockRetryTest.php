<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\CoinPurchaseService;
use App\Services\Payments\RefundSettlementService;
use Illuminate\Database\QueryException;
use PDOException;
use Tests\TestCase;

/**
 * Money-moving transactions that make no HTTP call retry a MySQL deadlock (40001 / 1213). The schema is migrated
 * per test instead of using RefreshDatabase on purpose: RefreshDatabase wraps each test in a transaction, and Laravel never retries a
 * nested transaction (the outer one is gone after a real deadlock), so the retry would be invisible there.
 */
final class RazorpayDeadlockRetryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // A fresh in-memory database per test, no wrapping transaction (so the service's own transaction is the outermost one).
        $this->artisan('migrate:fresh');
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => 'deadlock_key_secret', 'webhook_secret' => 'deadlock_webhook_secret',
            'business_name' => 'Luvzy', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5,
            'enabled' => true, 'mode' => 'test', 'currency' => 'INR', 'platforms' => ['website' => true, 'android' => false, 'ios' => false],
        ]]);
    }

    protected function tearDown(): void
    {
        CoinPurchase::flushEventListeners();
        CoinPurchase::clearBootedModels();
        WalletAccount::clearBootedModels();
        WalletLedgerEntry::clearBootedModels();
        parent::tearDown();
    }

    public function test_settling_a_purchase_survives_a_deadlock_on_the_first_attempt_and_credits_once(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchase($user);
        $deadlocks = $this->deadlockOnSave(1);

        $result = app(CoinPurchaseService::class)->settleWithOutcome($purchase, 'pay_DL1');

        $this->assertSame(2, $deadlocks->attempts);
        $this->assertSame('credited', $result['outcome']);
        $this->assertSame('paid', $purchase->fresh()->status);
        $this->assertSame(110, $this->balance($user));
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id)->count());
    }

    public function test_recording_a_gateway_failure_survives_a_deadlock(): void
    {
        $purchase = $this->purchase($this->buyer());
        $deadlocks = $this->deadlockOnSave(1);

        app(CoinPurchaseService::class)->recordFailure($purchase, 'BAD_REQUEST_ERROR', 'Declined');

        $this->assertSame(2, $deadlocks->attempts);
        $this->assertSame('failed', $purchase->fresh()->status);
    }

    public function test_a_refund_clawback_survives_a_deadlock_and_debits_once(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchase($user);
        app(CoinPurchaseService::class)->settleWithOutcome($purchase, 'pay_DL3');
        $deadlocks = $this->deadlockOnSave(1);

        $result = app(RefundSettlementService::class)->applyProcessedRefund($purchase->fresh(), 'rfnd_DL3', 500);

        $this->assertSame(2, $deadlocks->attempts);
        $this->assertSame('refunded', $result);
        $this->assertSame(83, $this->balance($user));
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id.':refund:rfnd_DL3')->count());
        $this->assertSame(['rfnd_DL3'], $purchase->fresh()->applied_refund_ids);
    }

    public function test_after_three_deadlocks_the_error_surfaces_and_nothing_was_credited(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchase($user);
        $deadlocks = $this->deadlockOnSave(3);

        try {
            app(CoinPurchaseService::class)->settleWithOutcome($purchase, 'pay_DL4');
            $this->fail('The deadlock should surface after the last attempt.');
        } catch (QueryException) {
            $this->assertSame(3, $deadlocks->attempts);
        }

        $this->assertSame('created', $purchase->fresh()->status);
        $this->assertSame(0, $this->balance($user));
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    /** Throws a MySQL deadlock from the first $times purchase saves and counts every save attempt. */
    private function deadlockOnSave(int $times): object
    {
        $state = new class
        {
            public int $attempts = 0;
        };
        CoinPurchase::saving(function () use ($state, $times): void {
            $state->attempts++;
            if ($state->attempts <= $times) {
                throw new QueryException('mysql', 'update `coin_purchases` set `status` = ?', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
            }
        });

        return $state;
    }

    private function buyer(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['status' => 'active', 'is_verified' => true])->save();

        return $user->fresh();
    }

    private function purchase(User $user): CoinPurchase
    {
        $package = CoinPackage::query()->first() ?? CoinPackage::query()->create([
            'code' => 'STARTER', 'name' => 'Starter', 'coin_amount' => 100, 'bonus_coins' => 10, 'price_minor' => 2000,
            'currency_code' => 'INR', 'is_active' => true, 'display_order' => 1, 'promotional_label' => null,
        ]);

        return CoinPurchase::query()->forceCreate([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => 100, 'bonus_coins' => 10, 'total_coins' => 110, 'amount_minor' => 2000, 'currency' => 'INR',
            'idempotency_key' => 'deadlock-key-'.$user->id, 'provider' => 'razorpay', 'provider_order_id' => 'order_DL'.$user->id,
            'status' => CoinPurchase::CREATED, 'mode' => 'test', 'platform' => 'website',
        ])->fresh();
    }

    private function balance(User $user): int
    {
        return (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->value('balance_units');
    }
}
