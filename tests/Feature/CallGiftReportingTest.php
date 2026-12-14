<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallSession;
use App\Models\CoinPurchase;
use App\Models\User;
use App\Services\Admin\CallSessionReportService;
use App\Services\Admin\FinanceUsageMetricsService;
use App\Services\Admin\PlatformEarningsService;
use App\Services\Calls\CallGiftService;
use App\Services\HostEarningsService;
use App\Services\Wallet\EarningsHoldService;
use App\Services\Wallet\RevenueShareCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/**
 * Where a call gift shows up after it is sent. Seeded video rate 40 coins/min, 30% host share, 20 paise per coin:
 * a boy funded with 440 coins has 400 left after minute 1 and can send 300 coins (6000 paise gross, 1800 for her).
 */
final class CallGiftReportingTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private const KEY = 'gift-key-0000001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
    }

    /** @return array{0:User,1:User,2:CallSession} */
    private function giftedCall(int $coins = 300): array
    {
        $boy = $this->boy(440);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        app(CallGiftService::class)->send($boy, $call, $this->giftFor($coins)->id, self::KEY);

        return [$boy, $girl, $call->fresh()];
    }

    public function test_wallet_history_shows_the_gift_with_its_label(): void
    {
        [$boy] = $this->giftedCall();

        $this->actingAs($boy)->getJson('/api/v1/wallet/transactions')->assertOk()
            ->assertJsonPath('data.0.type', 'gift')
            ->assertJsonPath('data.0.direction', 'debit')
            ->assertJsonPath('data.0.coins', 300)
            ->assertJsonPath('data.0.description', 'Call gift');
    }

    public function test_host_earnings_list_filters_gifts_and_reports_coins_and_commission(): void
    {
        [, $girl, $call] = $this->giftedCall();

        $response = $this->actingAs($girl)->getJson('/api/v1/host/earnings/transactions?type=gift')->assertOk();
        $response->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.type', 'gift')
            ->assertJsonPath('data.data.0.coins_consumed', 300)
            ->assertJsonPath('data.data.0.host_earnings', 1800)
            ->assertJsonPath('data.data.0.commission_percentage', $call->commission_percentage);

        // The unfiltered list and the lifetime figure include it next to the minute earning.
        $this->actingAs($girl)->getJson('/api/v1/host/earnings/transactions')->assertOk()->assertJsonCount(2, 'data.data');
        $this->assertSame(240 + 1800, app(HostEarningsService::class)->interactionPaise($girl));
        $this->actingAs($girl)->getJson('/api/v1/host/earnings/transactions?type=video')->assertOk()->assertJsonCount(1, 'data.data');
    }

    public function test_platform_earnings_split_the_gift_like_call_minutes(): void
    {
        [, , $call] = $this->giftedCall();
        $split = app(RevenueShareCalculator::class)->split(300, (string) $call->commission_percentage, (int) $call->coin_value_micro_inr);
        $this->assertSame(6000, $split->grossPaise);
        $this->assertSame(1800, $split->hostPaise);

        $platform = app(PlatformEarningsService::class)->summary(null, null);
        $this->assertSame(800 + $split->grossPaise, $platform['totalPaise']);
        $this->assertSame(240 + $split->hostPaise, $platform['hostPaise']);
        $this->assertSame(800 + 6000 - 240 - 1800, $platform['companyPaise']);
    }

    public function test_finance_metrics_include_gift_coins_and_host_paise(): void
    {
        $this->giftedCall();

        $usage = app(FinanceUsageMetricsService::class)->ledgerUsage(null, null);
        $this->assertSame(40, $usage['coinsConsumedByCalls']);
        $this->assertSame(300, $usage['coinsConsumedByGifts']);
        $this->assertSame(240, $usage['hostEarningsFromCallsPaise']);
        $this->assertSame(1800, $usage['hostEarningsFromGiftsPaise']);
        $this->assertSame(240 + 1800, $usage['hostEarningsAccruedPaise']);
    }

    public function test_a_chargeback_hold_covers_the_gift_recipient(): void
    {
        [$boy, $girl] = $this->giftedCall();
        // A purchase made before the gift: the host who received coins bought with it must be held.
        $purchase = CoinPurchase::query()->forceCreate([
            'user_id' => $boy->id, 'package_name' => 'Starter', 'package_code' => 'STARTER', 'coin_amount' => 100, 'bonus_coins' => 0,
            'total_coins' => 100, 'amount_minor' => 2000, 'currency' => 'INR', 'idempotency_key' => 'purchase-key-gift-1',
            'provider' => 'razorpay', 'status' => CoinPurchase::PAID, 'provider_order_id' => 'order_G1',
            'provider_payment_id' => 'pay_G1', 'paid_at' => now()->subHour(),
        ]);

        $this->assertContains($girl->id, app(EarningsHoldService::class)->hostsPaidBy($purchase));

        // A purchase made after the gift does not cover it.
        $later = CoinPurchase::query()->forceCreate([
            'user_id' => $boy->id, 'package_name' => 'Starter', 'package_code' => 'STARTER', 'coin_amount' => 100, 'bonus_coins' => 0,
            'total_coins' => 100, 'amount_minor' => 2000, 'currency' => 'INR', 'idempotency_key' => 'purchase-key-gift-2',
            'provider' => 'razorpay', 'status' => CoinPurchase::PAID, 'provider_order_id' => 'order_G2',
            'provider_payment_id' => 'pay_G2', 'paid_at' => now()->addHour(),
        ]);
        $this->assertSame([], app(EarningsHoldService::class)->hostsPaidBy($later));
    }

    public function test_the_admin_call_report_includes_gift_totals(): void
    {
        [, , $call] = $this->giftedCall();
        $reports = app(CallSessionReportService::class);

        $row = $reports->row($call);
        $this->assertSame(300, $row['giftCoins']);
        $this->assertSame(1800, $row['giftHostEarningsPaise']);

        $summary = $reports->summary([]);
        $this->assertSame(300, $summary['giftCoins']);
        $this->assertSame(1800, $summary['giftHostEarningsPaise']);
    }
}
