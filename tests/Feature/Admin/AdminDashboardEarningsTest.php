<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\CallSession;
use App\Models\ChatConversation;
use App\Models\ChatMessageAllowanceGrant;
use App\Models\User;
use App\Services\Admin\CoinRevenueSettingsService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\TestCase;

final class AdminDashboardEarningsTest extends TestCase
{
    use AdminFinanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_dashboard_shows_total_host_and_company_earnings_that_reconcile(): void
    {
        [$boy, $host] = [$this->member('Boy', '+919800000001'), $this->member('Host', '+919800000002')];
        // 3 minutes x 40 coins at INR 0.20: INR 8.00 per minute, host 30% = INR 2.40.
        $this->chargeMinutes($boy, $host, minutes: 3, coins: 40, coinValueMicroInr: 200000, hostPaisePerMinute: 240);
        // 2 minutes x 20 coins at INR 0.25: INR 5.00 per minute, host 30% = INR 1.50.
        $this->chargeMinutes($boy, $host, minutes: 2, coins: 20, coinValueMicroInr: 250000, hostPaisePerMinute: 150);
        // One chat pack: 30 coins at the default INR 0.20 = INR 6.00, host 30% = INR 1.80.
        $this->chargeChatPack($boy, $host, coins: 30, hostPaise: 180);
        $this->loginAs('super-admin');

        $this->get('/admin/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('metrics.finance.earnings.totalPaise', 2400 + 1000 + 600)
            ->where('metrics.finance.earnings.hostPaise', 720 + 300 + 180)
            ->where('metrics.finance.earnings.companyPaise', 4000 - 1200));
    }

    public function test_total_is_the_sum_of_per_charge_amounts_and_always_equals_host_plus_company(): void
    {
        [$boy, $host] = [$this->member('Boy', '+919800000001'), $this->member('Host', '+919800000002')];
        // INR 0.333333 per coin: 10 coins = INR 3.33333, so each minute is INR 3.33 (333 paise) and host gets 30% of the exact value.
        $this->chargeMinutes($boy, $host, minutes: 4, coins: 10, coinValueMicroInr: 333333, hostPaisePerMinute: 100);
        $this->loginAs('super-admin');

        $this->get('/admin/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('metrics.finance.earnings.totalPaise', 1332)
            ->where('metrics.finance.earnings.hostPaise', 400)
            ->where('metrics.finance.earnings.companyPaise', 932));
    }

    public function test_chat_packs_are_priced_with_the_coin_value_in_force_when_bought(): void
    {
        [$boy, $host] = [$this->member('Boy', '+919800000001'), $this->member('Host', '+919800000002')];
        $admin = $this->loginAs('super-admin');
        $this->chargeChatPack($boy, $host, coins: 30, hostPaise: 180, at: now()->subDays(10));
        // From 5 days ago a coin is worth INR 0.50.
        app(CoinRevenueSettingsService::class)->record('coin.inr_per_coin', 'coin_economy', '0.500000', 'decimal', Carbon::now()->subDays(5), true, $admin->id, 'Test change');
        $this->chargeChatPack($boy, $host, coins: 10, hostPaise: 150, at: now()->subDay());

        $this->get('/admin/dashboard?from='.now()->subDays(20)->toDateString().'&to='.now()->toDateString())->assertInertia(fn (Assert $page) => $page
            ->where('metrics.finance.earnings.totalPaise', 600 + 500)
            ->where('metrics.finance.earnings.hostPaise', 330)
            ->where('metrics.finance.earnings.companyPaise', 1100 - 330));
    }

    public function test_chat_pack_gross_uses_the_coin_value_snapshotted_when_the_pack_opened(): void
    {
        [$boy, $host] = [$this->member('Boy', '+919800000001'), $this->member('Host', '+919800000002')];
        $admin = $this->loginAs('super-admin');
        // Pack opened at INR 0.20 per coin; the value changed to INR 0.50 before the pack was completed and debited.
        $conversation = ChatConversation::query()->create(['boy_user_id' => $boy->id, 'girl_user_id' => $host->id]);
        $grant = ChatMessageAllowanceGrant::query()->create([
            'conversation_id' => $conversation->id, 'host_user_id' => $host->id, 'grant_type' => 'extension', 'plan_name_snapshot' => 'Pack',
            'plan_snapshot' => ['coin_value_micro_inr' => 200000], 'messages_granted' => 10, 'coins_charged' => 10, 'price_coins' => 10,
            'idempotency_key' => 'snapshot-pack', 'created_at' => now()->subDays(6),
        ]);
        app(CoinRevenueSettingsService::class)->record('coin.inr_per_coin', 'coin_economy', '0.500000', 'decimal', Carbon::now()->subDays(5), true, $admin->id, 'Test change');
        $this->ledgerEntry($boy, 'coins', 'debit', 10, 'chat_message_allowance', (string) $grant->id, now()->subDay());
        $this->ledgerEntry($host, 'earnings', 'credit', 60, 'chat_extension_earning', (string) $grant->id, now()->subDay());

        $this->get('/admin/dashboard?from='.now()->subDays(20)->toDateString().'&to='.now()->toDateString())->assertInertia(fn (Assert $page) => $page
            ->where('metrics.finance.earnings.totalPaise', 200)
            ->where('metrics.finance.earnings.hostPaise', 60)
            ->where('metrics.finance.earnings.companyPaise', 140));
    }

    public function test_earnings_follow_the_selected_date_range(): void
    {
        [$boy, $host] = [$this->member('Boy', '+919800000001'), $this->member('Host', '+919800000002')];
        $this->chargeMinutes($boy, $host, minutes: 1, coins: 40, coinValueMicroInr: 200000, hostPaisePerMinute: 240, at: now()->subDays(60));
        $this->chargeMinutes($boy, $host, minutes: 2, coins: 40, coinValueMicroInr: 200000, hostPaisePerMinute: 240);
        $this->loginAs('super-admin');

        $this->get('/admin/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('metrics.finance.earnings.totalPaise', 1600)
            ->where('metrics.finance.earnings.hostPaise', 480)
            ->where('metrics.finance.earnings.companyPaise', 1120));
        $this->get('/admin/dashboard?from='.now()->subDays(65)->toDateString().'&to='.now()->subDays(55)->toDateString())->assertInertia(fn (Assert $page) => $page
            ->where('metrics.finance.earnings.totalPaise', 800)
            ->where('metrics.finance.earnings.hostPaise', 240)
            ->where('metrics.finance.earnings.companyPaise', 560));
    }

    public function test_earnings_are_zero_when_nothing_was_spent(): void
    {
        $this->loginAs('super-admin');

        $this->get('/admin/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('metrics.finance.earnings.totalPaise', 0)
            ->where('metrics.finance.earnings.hostPaise', 0)
            ->where('metrics.finance.earnings.companyPaise', 0));
    }

    public function test_earnings_are_only_sent_to_admins_who_may_view_wallets(): void
    {
        [$boy, $host] = [$this->member('Boy', '+919800000001'), $this->member('Host', '+919800000002')];
        $this->chargeMinutes($boy, $host, minutes: 1, coins: 40, coinValueMicroInr: 200000, hostPaisePerMinute: 240);

        $this->loginWithPermissions(['payments.view', 'calls.view'], 'no-wallets@finance.example.test');
        $response = $this->get('/admin/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->missing('metrics.finance.earnings')
            ->where('can.walletsView', false));
        $this->assertStringNotContainsString('companyPaise', $response->getContent());

        $this->post('/admin/logout');
        $this->loginWithPermissions(['wallets.view'], 'wallets@finance.example.test');
        $this->get('/admin/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('metrics.finance.earnings.totalPaise', 800));
    }

    private function chargeMinutes(User $boy, User $host, int $minutes, int $coins, int $coinValueMicroInr, int $hostPaisePerMinute, ?Carbon $at = null): CallSession
    {
        $at ??= now();
        $call = $this->callSession($boy, $host, [
            'rate_coins_per_minute' => $coins, 'coin_value_micro_inr' => $coinValueMicroInr, 'billed_minutes' => $minutes,
            'coins_charged' => $coins * $minutes, 'host_earnings_paise' => $hostPaisePerMinute * $minutes, 'created_at' => $at,
        ]);
        for ($minute = 1; $minute <= $minutes; $minute++) {
            $this->ledgerEntry($boy, 'coins', 'debit', $coins, 'call_minute', (string) $call->id, $at);
            $this->ledgerEntry($host, 'earnings', 'credit', $hostPaisePerMinute, 'call_minute_earning', (string) $call->id, $at);
        }

        return $call;
    }

    private function chargeChatPack(User $boy, User $host, int $coins, int $hostPaise, ?Carbon $at = null): void
    {
        static $grant = 0;
        $grant++;
        $this->ledgerEntry($boy, 'coins', 'debit', $coins, 'chat_message_allowance', (string) $grant, $at);
        $this->ledgerEntry($host, 'earnings', 'credit', $hostPaise, 'chat_extension_earning', (string) $grant, $at);
    }
}
