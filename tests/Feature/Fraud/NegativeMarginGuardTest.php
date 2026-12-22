<?php

declare(strict_types=1);

namespace Tests\Feature\Fraud;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\CoinPackage;
use App\Models\CoinRevenueSettingRevision;
use App\Models\HostCallPlan;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\CoinPackageSeeder;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * F7: seeded economy = coin value 0.20, host share 30 percent (0.06 per coin), cheapest pack 0.0909 per coin (9 rupees, 99 coins).
 * A change that lifts the host share to the cheapest pack price per coin needs confirm_negative_margin=true.
 */
final class NegativeMarginGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([AdminAccessSeeder::class, CoinRevenueSettingsSeeder::class, HostCallPlanSeeder::class, CoinPackageSeeder::class]);
        $this->loginAs('super-admin');
    }

    private function loginAs(string $slug): AdminUser
    {
        $admin = AdminUser::query()->create(['name' => 'Finance', 'email' => $slug.'@margin.example.test', 'password' => Hash::make('correct-horse-battery-staple')]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $slug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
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

    public function test_coin_value_that_leaves_no_margin_needs_the_confirmation_and_the_revision_records_it(): void
    {
        // 0.31 x 30 percent = 0.093 per coin, above the cheapest pack (0.0909 per coin).
        $this->patchJson('/admin/coin-economy/settings', $this->settingsPayload(['inr_per_coin' => '0.310000']))
            ->assertStatus(422)->assertJsonValidationErrors('confirm_negative_margin');
        $this->assertSame(1, CoinRevenueSettingRevision::query()->where('setting_key', 'coin.inr_per_coin')->count());

        $this->patchJson('/admin/coin-economy/settings', $this->settingsPayload(['inr_per_coin' => '0.310000', 'confirm_negative_margin' => true]))->assertRedirect();
        $this->assertSame(2, CoinRevenueSettingRevision::query()->where('setting_key', 'coin.inr_per_coin')->count());
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'coin_revenue.settings_updated', 'after_values->scheduled_values->confirm_negative_margin' => true]);
    }

    public function test_a_normal_coin_value_save_is_unaffected(): void
    {
        $this->patchJson('/admin/coin-economy/settings', $this->settingsPayload(['inr_per_coin' => '0.250000']))->assertRedirect();
        $this->assertDatabaseMissing('admin_audit_logs', ['after_values->scheduled_values->confirm_negative_margin' => true]);
    }

    public function test_a_plan_commission_that_leaves_no_margin_needs_the_confirmation_and_is_audited(): void
    {
        // 0.20 x 46 percent = 0.092 per coin, above 0.0909.
        $this->postJson('/admin/host-plans', $this->planPayload(['commission_percentage' => '46.00']))
            ->assertStatus(422)->assertJsonValidationErrors('confirm_negative_margin');
        $this->assertDatabaseMissing('host_call_plans', ['slug' => 'gold']);

        $this->postJson('/admin/host-plans', $this->planPayload(['commission_percentage' => '46.00', 'confirm_negative_margin' => true]))->assertRedirect();
        $plan = HostCallPlan::query()->where('slug', 'gold')->firstOrFail();
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'host_plans.negative_margin_confirmed', 'subject_id' => (string) $plan->id, 'after_values->confirm_negative_margin' => true]);
    }

    public function test_a_normal_plan_save_and_an_inactive_high_commission_plan_are_unaffected(): void
    {
        $this->postJson('/admin/host-plans', $this->planPayload())->assertRedirect();
        $this->postJson('/admin/host-plans', $this->planPayload(['slug' => 'hidden', 'name' => 'Hidden', 'commission_percentage' => '90.00', 'is_active' => false]))->assertRedirect();
        $this->assertDatabaseMissing('admin_audit_logs', ['action' => 'host_plans.negative_margin_confirmed']);
    }

    public function test_a_cheap_pack_needs_the_confirmation_and_is_audited_while_a_normal_pack_is_unaffected(): void
    {
        // 1000 coins for INR 50 = 0.05 per coin, at or below the 0.06 host share.
        $this->postJson('/admin/coin-packages', $this->packagePayload(['price_minor' => 5000]))
            ->assertStatus(422)->assertJsonValidationErrors('confirm_negative_margin');
        $this->assertDatabaseMissing('coin_packages', ['code' => 'margin-pack']);

        $this->postJson('/admin/coin-packages', $this->packagePayload(['price_minor' => 5000, 'confirm_negative_margin' => true]))->assertRedirect();
        $package = CoinPackage::query()->where('code', 'margin-pack')->firstOrFail();
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'coin_packages.negative_margin_confirmed', 'subject_id' => (string) $package->id, 'after_values->confirm_negative_margin' => true]);

        $this->patchJson('/admin/coin-packages/'.$package->id, $this->packagePayload(['price_minor' => 30000]))->assertRedirect();
        $this->assertSame(30000, $package->fresh()->price_minor);
    }

    public function test_the_consistency_audit_warns_about_a_negative_margin_without_failing(): void
    {
        $this->artisan('payments:audit-consistency')->doesntExpectOutputToContain('Coin economy has no margin')->assertSuccessful();

        CoinPackage::query()->where('code', 'spark-package')->update(['price_minor' => 100]);
        $this->artisan('payments:audit-consistency')->expectsOutputToContain('Coin economy has no margin')->assertSuccessful();
    }
}
