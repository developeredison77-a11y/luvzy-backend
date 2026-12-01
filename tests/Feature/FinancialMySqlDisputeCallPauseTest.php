<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\DisputeSettlementService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\FinancialMySqlHarness;
use Tests\TestCase;

/** Run only against the explicitly provisioned synthetic MySQL database. */
final class FinancialMySqlDisputeCallPauseTest extends TestCase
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

    public function test_dispute_committing_before_waiting_call_stops_the_next_minute(): void
    {
        $plan = $this->plan(videoRate: 40);
        $buyer = $this->boy(500);
        $host = $this->girl($plan->id);
        $call = $this->ongoingCall($buyer, $host);
        $purchase = $this->paidPurchase($buyer);
        $run = $this->launch([['call-settle', ['call_id' => $call->id]]], label: 'dispute-before-call-minute');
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

        $this->assertSame(['ok:ended:1'], $result['results']);
        $this->assertNotNull($buyer->fresh()->coin_spending_paused_at);
        $this->assertSame(0, WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:2")->count());
        $this->assertSame(0, WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:2:earning")->count());
        $this->assertSame(460, (int) WalletAccount::query()->where('user_id', $buyer->id)->where('asset_type', 'coins')->value('balance_units'));
        $fresh = $call->fresh();
        $this->assertSame(1, (int) $fresh->billed_minutes);
        $this->assertSame($fresh->funded_until->format('Y-m-d H:i:s.u'), $fresh->ended_at->format('Y-m-d H:i:s.u'));
    }

    public function test_minute_committed_before_dispute_is_preserved_and_later_minute_is_blocked(): void
    {
        $plan = $this->plan(videoRate: 40);
        $buyer = $this->boy(500);
        $host = $this->girl($plan->id);
        $call = $this->ongoingCall($buyer, $host);
        $purchase = $this->paidPurchase($buyer);

        $this->assertSame(['ok:ongoing:2'], $this->race([['call-settle', ['call_id' => $call->id]]]));
        $this->assertSame('dispute_recorded', app(DisputeSettlementService::class)->apply('disp_'.bin2hex(random_bytes(6)), $purchase->provider_payment_id, 'open'));
        $call->fresh()->forceFill(['answered_at' => now()->subSeconds(130), 'caller_last_seen_at' => now(), 'callee_last_seen_at' => now()])->save();
        $this->assertSame(['ok:ended:2'], $this->race([['call-settle', ['call_id' => $call->id]]]));
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:2")->count());
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:2:earning")->count());
        $this->assertSame(0, WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:3")->count());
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
