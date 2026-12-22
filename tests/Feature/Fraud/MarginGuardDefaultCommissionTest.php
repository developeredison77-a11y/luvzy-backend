<?php

declare(strict_types=1);

namespace Tests\Feature\Fraud;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\CoinPackage;
use App\Models\HostCallPlan;
use App\Services\Admin\CoinRevenueSettingsService;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\CoinPackageSeeder;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Margin guard: the host share is the highest active plan commission (what billing applies; finance.default_host_commission_percent
 * is never read by billing). A save only prompts when it makes the economy negative or worse than it was.
 *
 * Seeded economy: coin value 0.20, plans 30 percent (0.06 per coin), cheapest pack 0.090909 per coin (INR 9 for 99 coins).
 * Flip point: 45.4545 percent, so 45.45 is fine and 45.46 is negative.
 */
final class MarginGuardDefaultCommissionTest extends TestCase
{
    use RefreshDatabase;

    private AdminUser $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([AdminAccessSeeder::class, CoinRevenueSettingsSeeder::class, HostCallPlanSeeder::class, CoinPackageSeeder::class]);
        $this->admin = AdminUser::query()->create(['name' => 'Finance', 'email' => 'default-commission@margin.example.test', 'password' => Hash::make('correct-horse-battery-staple')]);
        $this->admin->roles()->attach(AdminRole::query()->where('slug', 'super-admin')->value('id'));
        $this->post('/admin/login', ['email' => $this->admin->email, 'password' => 'correct-horse-battery-staple']);
    }

    /** @param array<string, mixed> $overrides */
    private function settingsPayload(array $overrides = []): array
    {
        return array_replace([
            'reason' => 'Approved finance configuration update.', 'effective_from' => now()->format('Y-m-d H:i:s'),
            'inr_per_coin' => '0.200000', 'coin_active' => true, 'default_host_commission_percent' => '30.00', 'minimum_settlement_minor' => 50000,
            'currency_code' => 'INR', 'sale_tax_configured' => true, 'sale_tax_percent' => '0.00', 'sale_tax_basis' => 'exclusive',
            'razorpay_active' => true, 'razorpay_fee_percent' => '2.0000', 'razorpay_fixed_fee_minor' => 0, 'razorpay_fee_tax_percent' => '18.00',
            'audio_configured' => false, 'audio_cost_minor' => null, 'audio_currency_code' => 'USD', 'audio_currency_minor_digits' => 2,
            'audio_inr_per_currency_unit' => null, 'audio_billable_participants' => 2, 'video_configured' => false, 'video_cost_minor' => null,
            'video_currency_code' => 'USD', 'video_currency_minor_digits' => 2, 'video_inr_per_currency_unit' => null, 'video_billable_participants' => 2,
            'video_tier' => 'standard',
        ], $overrides);
    }

    /** @param array<string, mixed> $overrides */
    private function planPayload(array $overrides = []): array
    {
        return array_replace([
            'name' => 'Gold', 'slug' => 'gold', 'description' => null, 'chat_message_limit' => 20, 'chat_coins_per_package' => 10, 'audio_coins_per_minute' => 20,
            'video_coins_per_minute' => 40, 'commission_percentage' => '30.00', 'is_active' => true, 'is_default' => false, 'sort_order' => 9,
            'reason' => 'Margin guard test plan.',
        ], $overrides);
    }

    /** @param array<string, mixed> $overrides */
    private function packagePayload(array $overrides = []): array
    {
        return array_replace([
            'code' => 'margin-pack', 'name' => 'Margin pack', 'coin_amount' => 1000, 'bonus_coins' => 0, 'price_minor' => 30000, 'is_active' => true,
            'display_order' => 60000, 'reason' => 'Margin guard test package.',
        ], $overrides);
    }

    private function setDefaultCommission(string $percent): void
    {
        app(CoinRevenueSettingsService::class)->record('finance.default_host_commission_percent', 'host_commission', $percent, 'decimal', now(), true, $this->admin->id, 'Test default commission.');
    }

    private function assertNoMarginAudit(): void
    {
        foreach (['coin_revenue', 'host_plans', 'coin_packages'] as $prefix) {
            $this->assertDatabaseMissing('admin_audit_logs', ['action' => $prefix.'.negative_margin_confirmed']);
        }
    }

    /** Makes the economy negative the way an owner could have saved it: one cheap pack (0.05 per coin) against 30 percent plans (0.06). */
    private function makeEconomyNegative(): CoinPackage
    {
        $this->postJson('/admin/coin-packages', $this->packagePayload(['price_minor' => 5000, 'confirm_negative_margin' => true]))->assertRedirect();
        $this->postJson('/admin/host-plans', $this->planPayload())->assertRedirect();
        $package = CoinPackage::query()->where('code', 'margin-pack')->firstOrFail();
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'coin_packages.negative_margin_confirmed']);

        return $package;
    }

    public function test_normal_pack_and_plan_saves_on_the_seeded_economy_do_not_prompt(): void
    {
        $this->postJson('/admin/coin-packages', $this->packagePayload())->assertRedirect();
        $this->postJson('/admin/host-plans', $this->planPayload())->assertRedirect();
        $this->patchJson('/admin/coin-economy/settings', $this->settingsPayload())->assertRedirect();
        $this->assertNoMarginAudit();
    }

    public function test_a_saved_default_commission_above_every_plan_does_not_make_normal_saves_prompt(): void
    {
        $this->setDefaultCommission('90.00'); // 0.18 per coin: far above the cheapest pack, but billing never applies it

        $this->postJson('/admin/coin-packages', $this->packagePayload())->assertRedirect();
        $this->postJson('/admin/host-plans', $this->planPayload())->assertRedirect();
        $plan = HostCallPlan::query()->where('slug', 'gold')->firstOrFail();
        $this->patchJson('/admin/host-plans/'.$plan->id, $this->planPayload(['name' => 'Gold 2']))->assertRedirect();
        $this->assertNoMarginAudit();
    }

    public function test_a_settings_save_that_only_changes_the_default_commission_does_not_prompt(): void
    {
        $this->patchJson('/admin/coin-economy/settings', $this->settingsPayload(['default_host_commission_percent' => '99.00']))->assertRedirect();
        $this->patchJson('/admin/coin-economy/settings', $this->settingsPayload(['default_host_commission_percent' => '0.00']))->assertRedirect();
        $this->assertNoMarginAudit();
    }

    public function test_a_plan_commission_raised_above_the_flip_point_prompts_and_the_confirmation_is_audited(): void
    {
        $this->postJson('/admin/host-plans', $this->planPayload())->assertRedirect();
        $plan = HostCallPlan::query()->where('slug', 'gold')->firstOrFail();

        $this->patchJson('/admin/host-plans/'.$plan->id, $this->planPayload(['commission_percentage' => '46.00']))
            ->assertStatus(422)->assertJsonValidationErrors('confirm_negative_margin');
        $this->assertSame('30.00', $plan->fresh()->commission_percentage);

        $this->patchJson('/admin/host-plans/'.$plan->id, $this->planPayload(['commission_percentage' => '46.00', 'confirm_negative_margin' => true]))->assertRedirect();
        $this->assertSame('46.00', $plan->fresh()->commission_percentage);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'host_plans.negative_margin_confirmed', 'subject_id' => (string) $plan->id, 'after_values->confirm_negative_margin' => true]);
    }

    public function test_boundary_just_below_the_flip_point_passes_and_just_above_prompts(): void
    {
        // 0.20 x 45.45 percent = 0.0909 < 0.090909; 0.20 x 45.46 percent = 0.09092 >= 0.090909.
        $this->postJson('/admin/host-plans', $this->planPayload(['commission_percentage' => '45.45']))->assertRedirect();
        $this->assertNoMarginAudit();
        $this->postJson('/admin/host-plans', $this->planPayload(['slug' => 'over', 'name' => 'Over', 'commission_percentage' => '45.46']))->assertStatus(422);
    }

    public function test_boundary_host_share_exactly_equal_to_the_cheapest_pack_counts_as_negative(): void
    {
        HostCallPlan::query()->update(['commission_percentage' => '25.00']); // 0.20 x 25 percent = 0.05 per coin

        // INR 50 for 1000 coins = exactly 0.05 per coin: the existing >= rule treats equal as no margin.
        $this->postJson('/admin/coin-packages', $this->packagePayload(['price_minor' => 5000]))->assertStatus(422)->assertJsonValidationErrors('confirm_negative_margin');
        $this->postJson('/admin/coin-packages', $this->packagePayload(['price_minor' => 5001]))->assertRedirect();
        $this->assertNoMarginAudit();
    }

    public function test_an_unrelated_save_on_an_already_negative_economy_does_not_prompt(): void
    {
        $package = $this->makeEconomyNegative();
        $plan = HostCallPlan::query()->where('slug', 'gold')->firstOrFail();
        $audits = fn (): int => (int) \DB::table('admin_audit_logs')->where('action', 'like', '%negative_margin_confirmed')->count();
        $this->assertSame(1, $audits());

        $this->patchJson('/admin/coin-packages/'.$package->id, $this->packagePayload(['price_minor' => 5000, 'name' => 'Renamed pack']))->assertRedirect(); // rename
        $this->patchJson('/admin/host-plans/'.$plan->id, $this->planPayload(['name' => 'Gold renamed']))->assertRedirect(); // plan edit without commission/active change
        $this->patchJson('/admin/coin-economy/settings', $this->settingsPayload(['default_host_commission_percent' => '55.00']))->assertRedirect(); // unused default
        $this->postJson('/admin/coin-packages', $this->packagePayload(['code' => 'hidden', 'display_order' => 60001, 'price_minor' => 100, 'is_active' => false]))->assertRedirect(); // inactive pack
        $this->patchJson('/admin/coin-packages/'.$package->id, $this->packagePayload(['price_minor' => 5500]))->assertRedirect(); // improves margin
        $this->patchJson('/admin/coin-economy/settings', $this->settingsPayload(['inr_per_coin' => '0.150000']))->assertRedirect(); // lower coin value improves margin

        $this->assertSame(1, $audits());
    }

    public function test_a_worsening_save_on_an_already_negative_economy_prompts(): void
    {
        $package = $this->makeEconomyNegative();
        $plan = HostCallPlan::query()->where('slug', 'gold')->firstOrFail();

        $this->patchJson('/admin/coin-packages/'.$package->id, $this->packagePayload(['price_minor' => 4000]))->assertStatus(422)->assertJsonValidationErrors('confirm_negative_margin'); // cheaper per coin
        $this->patchJson('/admin/host-plans/'.$plan->id, $this->planPayload(['commission_percentage' => '35.00']))->assertStatus(422)->assertJsonValidationErrors('confirm_negative_margin'); // higher share
        $this->patchJson('/admin/coin-economy/settings', $this->settingsPayload(['inr_per_coin' => '0.250000']))->assertStatus(422)->assertJsonValidationErrors('confirm_negative_margin'); // higher coin value

        $this->patchJson('/admin/host-plans/'.$plan->id, $this->planPayload(['commission_percentage' => '35.00', 'confirm_negative_margin' => true]))->assertRedirect();
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'host_plans.negative_margin_confirmed', 'subject_id' => (string) $plan->id]);
    }

    public function test_a_coin_value_change_that_creates_negativity_prompts_and_is_audited_when_confirmed(): void
    {
        // 0.31 x 30 percent = 0.093 per coin, above 0.090909.
        $this->patchJson('/admin/coin-economy/settings', $this->settingsPayload(['inr_per_coin' => '0.310000']))->assertStatus(422)->assertJsonValidationErrors('confirm_negative_margin');
        $this->patchJson('/admin/coin-economy/settings', $this->settingsPayload(['inr_per_coin' => '0.310000', 'confirm_negative_margin' => true]))->assertRedirect();
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'coin_revenue.negative_margin_confirmed', 'after_values->inr_per_coin' => '0.310000']);
    }

    public function test_the_stored_plans_packs_and_default_setting_are_not_modified_by_the_check(): void
    {
        $this->setDefaultCommission('40.00');
        $plans = HostCallPlan::query()->orderBy('id')->pluck('commission_percentage', 'id')->all();
        $packs = CoinPackage::query()->orderBy('id')->pluck('price_minor', 'id')->all();

        $this->postJson('/admin/host-plans', $this->planPayload(['commission_percentage' => '46.00']))->assertStatus(422);
        $this->postJson('/admin/coin-packages', $this->packagePayload(['price_minor' => 5000]))->assertStatus(422);

        $this->assertSame($plans, HostCallPlan::query()->orderBy('id')->pluck('commission_percentage', 'id')->all());
        $this->assertSame($packs, CoinPackage::query()->orderBy('id')->pluck('price_minor', 'id')->all());
        $this->assertSame('40.00', app(CoinRevenueSettingsService::class)->currentValue('finance.default_host_commission_percent'));
    }
}
