<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\CallSession;
use App\Models\CoinPurchase;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\TestCase;

final class AdminFinanceAnalyticsTest extends TestCase
{
    use AdminFinanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_dashboard_aggregates_purchases_calls_and_ledger_usage_for_the_selected_range(): void
    {
        $this->seedActivity();
        $this->loginAs('super-admin');

        $this->get('/admin/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
            // Paid purchases in range: 2000 + 5000 (the refunded one counts its full amount, with 1000 refunded).
            ->where('metrics.finance.payments.purchases', 2)
            ->where('metrics.finance.payments.coinsSold', 110 + 330)
            ->where('metrics.finance.payments.refundedPurchases', 1)
            ->where('metrics.finance.payments.coinsClawedBack', 55)
            ->where('metrics.finance.payments.byCurrency.0.currency', 'INR')
            ->where('metrics.finance.payments.byCurrency.0.grossMinor', 7000)
            ->where('metrics.finance.payments.byCurrency.0.refundedMinor', 1000)
            ->where('metrics.calls.total', 3)
            ->where('metrics.calls.statuses.ended', 2)
            ->where('metrics.calls.statuses.missed', 1)
            ->where('metrics.calls.billedMinutes', 6)
            ->where('metrics.calls.coinsCharged', 240)
            ->where('metrics.calls.hostEarningsPaise', 1440)
            ->where('metrics.finance.usage.coinsConsumedByCalls', 240)
            ->where('metrics.finance.usage.coinsConsumedByChat', 30)
            ->where('metrics.finance.usage.hostEarningsFromCallsPaise', 1440)
            ->where('metrics.finance.usage.hostEarningsFromChatPaise', 180)
            ->where('metrics.finance.usage.hostEarningsAccruedPaise', 1620)
            ->where('availability.payments.available', true)
            ->where('availability.callsAndChat.available', true)
            ->where('availability.recognizedRevenue.available', false)
            ->where('availability.settlements.available', false)
            ->where('can.paymentsView', true)
            ->where('can.callsView', true));
    }

    public function test_dashboard_aggregates_follow_the_date_range_filters(): void
    {
        $this->seedActivity();
        $this->loginAs('super-admin');
        $from = now()->subDays(60)->toDateString();
        $to = now()->subDays(40)->toDateString();

        $this->get('/admin/dashboard?from='.$from.'&to='.$to)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('metrics.finance.payments.purchases', 1)
            ->where('metrics.finance.payments.byCurrency.0.grossMinor', 9900)
            ->where('metrics.calls.total', 1)
            ->where('metrics.calls.billedMinutes', 1)
            ->where('metrics.finance.usage.coinsConsumedByCalls', 0));

        $empty = now()->subDays(200)->toDateString();
        $this->get('/admin/dashboard?from='.$empty.'&to='.now()->subDays(190)->toDateString())->assertInertia(fn (Assert $page) => $page
            ->where('metrics.finance.payments.purchases', 0)
            ->where('metrics.finance.payments.byCurrency', [])
            ->where('metrics.calls.total', 0));
    }

    public function test_dashboard_range_boundaries_use_the_reporting_timezone_start_and_end_of_day(): void
    {
        $this->travelTo(Carbon::parse('2026-11-19 10:00:00', 'UTC'));
        $member = $this->member();
        $this->purchase($member, ['amount_minor' => 1000, 'paid_at' => Carbon::parse('2026-11-18 23:59:59', 'UTC')]);
        $this->purchase($member, ['amount_minor' => 2000, 'paid_at' => Carbon::parse('2026-11-19 00:00:00', 'UTC')]);
        $this->loginAs('super-admin');

        $this->get('/admin/dashboard?from=2026-11-19&to=2026-11-19')->assertInertia(fn (Assert $page) => $page
            ->where('metrics.finance.payments.purchases', 1)
            ->where('metrics.finance.payments.byCurrency.0.grossMinor', 2000));
    }

    public function test_financial_aggregates_are_permission_scoped(): void
    {
        $this->seedActivity();
        $this->loginAs('analytics-viewer');

        $response = $this->get('/admin/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->missing('metrics.finance.payments')
            ->missing('metrics.finance.usage')
            ->missing('metrics.calls')
            ->where('can.paymentsView', false)
            ->where('can.callsView', false));
        $this->assertStringNotContainsString('grossMinor', $response->getContent());

        $this->post('/admin/logout');
        $this->loginWithPermissions(['payments.view'], 'payments-only@finance.example.test');
        $this->get('/admin/dashboard')->assertInertia(fn (Assert $page) => $page
            ->has('metrics.finance.payments')
            ->missing('metrics.finance.usage')
            ->missing('metrics.calls'));
    }

    public function test_coin_economy_page_reports_all_time_aggregates_and_keeps_unavailable_items_labelled(): void
    {
        $this->seed(CoinRevenueSettingsSeeder::class);
        $this->seedActivity();
        $this->loginAs('finance-manager');

        $this->get('/admin/coin-economy')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Admin/CoinRevenue/Index')
            ->where('reconciliation.payments.purchases', 3)
            ->where('reconciliation.payments.byCurrency.0.grossMinor', 16900)
            ->where('reconciliation.payments.byCurrency.0.refundedMinor', 1000)
            ->where('reconciliation.calls.total', 4)
            ->where('reconciliation.calls.billedMinutes', 7)
            ->where('reconciliation.usage.hostEarningsAccruedPaise', 1620 + 240)
            ->where('availability.actualRevenue', false)
            ->where('availability.actualGatewayFees', false)
            ->where('availability.actualAgoraUsage', false)
            ->where('availability.hostSettlements', false)
            ->where('availability.profit', false));
    }

    public function test_coin_economy_aggregates_are_hidden_without_the_matching_permissions(): void
    {
        $this->seed(CoinRevenueSettingsSeeder::class);
        $this->seedActivity();
        $this->loginWithPermissions(['coin_revenue.manage'], 'economy-only@finance.example.test');

        $this->get('/admin/coin-economy')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('reconciliation.payments', null)
            ->where('reconciliation.calls', null)
            ->where('reconciliation.usage', null));
    }

    private function seedActivity(): void
    {
        $buyer = $this->member('Buyer', '+919800000001');
        $host = $this->member('Host', '+919800000002');

        // In the default 30-day range.
        $this->purchase($buyer, ['amount_minor' => 2000, 'total_coins' => 110, 'paid_at' => now()->subDays(2)]);
        $this->purchase($buyer, ['amount_minor' => 5000, 'total_coins' => 330, 'status' => CoinPurchase::PARTIALLY_REFUNDED, 'refunded_minor' => 1000, 'coins_clawed_back' => 55, 'paid_at' => now()->subDays(3)]);
        $this->purchase($buyer, ['status' => CoinPurchase::FAILED, 'provider_payment_id' => null, 'paid_at' => null]);
        // Outside it.
        $this->purchase($buyer, ['amount_minor' => 9900, 'total_coins' => 700, 'paid_at' => now()->subDays(50)]);

        $recent = now()->subDay();
        $this->callSession($buyer, $host, ['created_at' => $recent]);
        $this->callSession($buyer, $host, ['created_at' => $recent]);
        $this->callSession($buyer, $host, ['created_at' => $recent, 'status' => CallSession::STATUS_MISSED, 'is_billable' => false, 'billed_minutes' => 0, 'coins_charged' => 0, 'host_earnings_paise' => 0, 'answered_at' => null, 'ended_at' => null, 'end_reason' => 'timeout', 'ended_by_user_id' => null]);
        $this->callSession($buyer, $host, ['created_at' => now()->subDays(50), 'billed_minutes' => 1, 'coins_charged' => 40, 'host_earnings_paise' => 240]);

        $this->ledgerEntry($buyer, 'coins', 'debit', 120, 'call_minute', '1', $recent);
        $this->ledgerEntry($buyer, 'coins', 'debit', 120, 'call_minute', '2', $recent);
        $this->ledgerEntry($buyer, 'coins', 'debit', 30, 'chat_message_allowance', '1', $recent);
        $this->ledgerEntry($host, 'earnings', 'credit', 720, 'call_minute_earning', '1', $recent);
        $this->ledgerEntry($host, 'earnings', 'credit', 720, 'call_minute_earning', '2', $recent);
        $this->ledgerEntry($host, 'earnings', 'credit', 180, 'chat_extension_earning', '1', $recent);
        $this->ledgerEntry($host, 'earnings', 'credit', 240, 'call_minute_earning', '4', now()->subDays(50));
        // Unrelated postings must not count as consumption or earnings.
        $this->ledgerEntry($buyer, 'coins', 'credit', 999, 'admin_adjustment', '1', $recent);
    }
}
