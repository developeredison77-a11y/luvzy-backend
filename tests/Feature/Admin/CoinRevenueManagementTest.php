<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\CoinRevenueSettingRevision;
use App\Models\HostCallPlan;
use App\Models\OperationalExpense;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\Wallet\EarningsMaturationService;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class CoinRevenueManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_settings_seeder_is_idempotent_and_preserves_admin_values_without_seeding_agora_costs(): void
    {
        $this->seed(CoinRevenueSettingsSeeder::class);
        $coin = CoinRevenueSettingRevision::query()->where('setting_key', 'coin.inr_per_coin')->firstOrFail();
        CoinRevenueSettingRevision::query()->create([
            'setting_key' => 'coin.inr_per_coin', 'category' => 'coin_economy', 'setting_value' => '0.350000',
            'data_type' => 'decimal', 'effective_from' => now()->addSecond(), 'is_active' => true,
            'change_reason' => 'Administrator-adjusted conversion for idempotency test.',
        ]);
        $this->seed(CoinRevenueSettingsSeeder::class);

        $this->assertSame(6, CoinRevenueSettingRevision::query()->count());
        $this->assertSame('0.350000', CoinRevenueSettingRevision::query()->where('setting_key', 'coin.inr_per_coin')->latest('effective_from')->firstOrFail()->setting_value);
        $this->assertDatabaseMissing('coin_revenue_setting_revisions', ['setting_key' => 'agora.audio.standard']);
        $this->assertDatabaseHas('coin_revenue_setting_revisions', ['setting_key' => 'gateway.razorpay']);
    }

    public function test_finance_admin_can_save_effective_settings_and_settings_do_not_change_wallet_balances(): void
    {
        $this->seed(CoinRevenueSettingsSeeder::class);
        $admin = $this->loginAs('finance-manager');
        $user = User::factory()->create();
        $wallet = WalletAccount::query()->forceCreate(['user_id' => $user->id, 'asset_type' => 'coins', 'unit_code' => 'COIN', 'balance_units' => 120, 'is_active' => true]);

        $this->patch('/admin/coin-economy/settings', $this->settingsPayload())->assertRedirect();

        $this->assertSame(120, $wallet->fresh()->balance_units);
        $this->assertDatabaseHas('coin_revenue_setting_revisions', ['setting_key' => 'coin.inr_per_coin', 'setting_value' => '0.200000']);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'coin_revenue.settings_updated', 'admin_user_id' => $admin->id]);
        $this->assertSame(2, CoinRevenueSettingRevision::query()->where('setting_key', 'coin.inr_per_coin')->count());
    }

    public function test_the_coin_value_must_be_a_plain_decimal_because_it_prices_every_paid_service(): void
    {
        $this->seed(CoinRevenueSettingsSeeder::class);
        $this->loginAs('finance-manager');

        foreach (['.5', '+0.5', '00.50', '0'] as $bad) {
            $this->from('/admin/coin-economy')->patch('/admin/coin-economy/settings', $this->settingsPayload(['inr_per_coin' => $bad]))
                ->assertSessionHasErrors('inr_per_coin');
        }
        $this->assertSame(1, CoinRevenueSettingRevision::query()->where('setting_key', 'coin.inr_per_coin')->count());
    }

    public function test_non_finance_admin_cannot_view_or_update_coin_revenue_settings(): void
    {
        $this->loginAs('customer-support');

        $this->get('/admin/coin-economy')->assertForbidden();
        $this->patch('/admin/coin-economy/settings', $this->settingsPayload())->assertForbidden();
    }

    public function test_finance_page_shows_plan_price_equivalents_from_the_current_coin_value(): void
    {
        $this->seed([CoinRevenueSettingsSeeder::class, HostCallPlanSeeder::class]);
        $this->loginAs('finance-manager');

        $this->get('/admin/coin-economy')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Admin/CoinRevenue/Index')
            ->where('settings.inrPerCoin', '0.200000')
            ->where('settings.coinsPerInr', '5.00')
            ->where('plans.0.chat_price_minor', '200')
            ->where('plans.0.audio_price_minor', '400')
            ->where('plans.0.video_price_minor', '800'));
    }

    public function test_preview_uses_integer_money_calculation_and_reports_estimates(): void
    {
        $this->seed([CoinRevenueSettingsSeeder::class, HostCallPlanSeeder::class]);
        $this->loginAs('finance-manager');
        $this->patch('/admin/coin-economy/settings', $this->settingsPayload([
            'audio_configured' => true,
            'audio_cost_minor' => 1,
            'audio_currency_code' => 'USD',
            'audio_currency_minor_digits' => 2,
            'audio_inr_per_currency_unit' => '80.000000',
        ]))->assertRedirect();

        $friendly = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $this->postJson('/admin/coin-economy/preview', [
            'interaction_type' => 'audio', 'plan_id' => $friendly->id, 'coins' => 40, 'units' => 1,
            'allocated_overhead_minor' => 100,
        ])->assertOk()
            ->assertJsonPath('data.gross_equivalent_minor', '800')
            ->assertJsonPath('data.gateway_fee_minor', '16')
            ->assertJsonPath('data.gateway_tax_minor', '3')
            ->assertJsonPath('data.agora_cost_minor', '160')
            ->assertJsonPath('data.eligible_net_minor', '621')
            // The host gets exactly what is credited: 30% of the full 800 = 240; the company's 560 carries the costs.
            ->assertJsonPath('data.host_earnings_minor', '240')
            ->assertJsonPath('data.company_share_minor', '560')
            ->assertJsonPath('data.platform_contribution_minor', '381')
            ->assertJsonPath('data.estimated_operating_profit_minor', '281')
            ->assertJsonPath('data.classification', 'estimate_only_coin_equivalent_not_realized_revenue');

        $this->assertDatabaseCount('wallet_ledger_entries', 0);
    }

    public function test_missing_tax_or_agora_cost_does_not_invent_eligible_revenue(): void
    {
        $this->seed([CoinRevenueSettingsSeeder::class, HostCallPlanSeeder::class]);
        $this->loginAs('finance-manager');
        $friendly = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();

        $this->postJson('/admin/coin-economy/preview', [
            'interaction_type' => 'audio', 'plan_id' => $friendly->id, 'coins' => 40, 'units' => 1,
        ])->assertOk()
            ->assertJsonPath('data.gross_equivalent_minor', '800')
            ->assertJsonPath('data.eligible_net_minor', null)
            // The host's share does not depend on costs, so it is always known; the company's net after costs is not.
            ->assertJsonPath('data.host_earnings_minor', '240')
            ->assertJsonPath('data.platform_contribution_minor', null)
            ->assertJsonCount(2, 'data.missing_inputs');
    }

    public function test_expense_records_are_audited_and_status_updates_are_idempotent_in_amount(): void
    {
        $this->loginAs('finance-manager');
        $expensePayload = [
            'idempotency_key' => '7ebfc863-c3e6-4d99-95b2-a8d5be56e724',
            'name' => 'Hosting invoice', 'category' => 'server', 'amount_minor' => 12500,
            'currency_code' => 'INR', 'recurrence' => 'monthly', 'period_start' => '2026-11-01',
            'period_end' => '2026-11-30', 'description' => 'Monthly infrastructure invoice',
            'payment_status' => 'planned', 'reason' => 'Record approved hosting budget.',
        ];
        $this->post('/admin/coin-economy/expenses', $expensePayload)->assertRedirect();
        $this->post('/admin/coin-economy/expenses', $expensePayload)->assertRedirect();

        $expense = OperationalExpense::query()->firstOrFail();
        $this->assertDatabaseCount('operational_expenses', 1);
        $this->patch("/admin/coin-economy/expenses/{$expense->id}/status", [
            'payment_status' => 'paid', 'reason' => 'Invoice payment verified by finance.',
        ])->assertRedirect();

        $this->assertSame(12500, $expense->fresh()->amount_minor);
        $this->assertSame('paid', $expense->fresh()->payment_status);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'coin_revenue.expense_created']);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'coin_revenue.expense_status_updated']);
    }

    /** @return array<string, mixed> */
    public function test_earnings_hold_days_is_saved_with_the_settings_audited_and_validated(): void
    {
        $this->seed(CoinRevenueSettingsSeeder::class);
        $admin = $this->loginAs('finance-manager');

        $this->patch('/admin/coin-economy/settings', $this->settingsPayload(['earnings_hold_days' => 14]))->assertRedirect();
        $this->assertDatabaseHas('coin_revenue_setting_revisions', ['setting_key' => 'finance.earnings_hold_days', 'setting_value' => '14', 'updated_by_admin_id' => $admin->id]);
        $this->assertSame(14, app(EarningsMaturationService::class)->holdDays());
        $this->get('/admin/coin-economy')->assertInertia(fn ($page) => $page->where('settings.earningsHoldDays', 14));
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'coin_revenue.settings_updated', 'admin_user_id' => $admin->id]);

        $this->patch('/admin/coin-economy/settings', $this->settingsPayload(['earnings_hold_days' => 400]))->assertSessionHasErrors('earnings_hold_days');
        $this->patch('/admin/coin-economy/settings', $this->settingsPayload(['earnings_hold_days' => -1]))->assertSessionHasErrors('earnings_hold_days');
        $this->assertSame(1, CoinRevenueSettingRevision::query()->where('setting_key', 'finance.earnings_hold_days')->count());

        // Omitted: the current value is kept and no revision is written.
        $this->patch('/admin/coin-economy/settings', $this->settingsPayload())->assertRedirect();
        $this->assertSame(1, CoinRevenueSettingRevision::query()->where('setting_key', 'finance.earnings_hold_days')->count());
        $this->assertSame(14, app(EarningsMaturationService::class)->holdDays());
    }

    private function settingsPayload(array $overrides = []): array
    {
        return array_replace([
            'reason' => 'Approved finance configuration update.',
            'effective_from' => now()->format('Y-m-d H:i:s'),
            'inr_per_coin' => '0.200000', 'coin_active' => true,
            'default_host_commission_percent' => '30.00', 'minimum_settlement_minor' => 50000,
            'currency_code' => 'INR', 'sale_tax_configured' => true, 'sale_tax_percent' => '0.00', 'sale_tax_basis' => 'exclusive',
            'razorpay_active' => true, 'razorpay_fee_percent' => '2.0000',
            'razorpay_fixed_fee_minor' => 0, 'razorpay_fee_tax_percent' => '18.00',
            'audio_configured' => false, 'audio_cost_minor' => null, 'audio_currency_code' => 'USD',
            'audio_currency_minor_digits' => 2, 'audio_inr_per_currency_unit' => null, 'audio_billable_participants' => 2,
            'video_configured' => false, 'video_cost_minor' => null, 'video_currency_code' => 'USD',
            'video_currency_minor_digits' => 2, 'video_inr_per_currency_unit' => null, 'video_billable_participants' => 2,
            'video_tier' => 'standard',
        ], $overrides);
    }

    private function loginAs(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Finance Test Admin',
            'email' => $roleSlug.'@coin-revenue.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
