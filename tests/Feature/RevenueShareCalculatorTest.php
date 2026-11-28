<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\HostCallPlan;
use App\Services\Wallet\RevenueShareCalculator;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

/** The single revenue split used by chat packs, audio calls and video calls. */
final class RevenueShareCalculatorTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_service_is_priced_from_the_girls_plan_and_split_30_percent_to_her_70_to_the_company(): void
    {
        $this->seed(HostCallPlanSeeder::class);
        $calculator = app(RevenueShareCalculator::class);
        $plan = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $plan->forceFill(['chat_coins_per_package' => 10, 'audio_coins_per_minute' => 20, 'video_coins_per_minute' => 40, 'commission_percentage' => '30.00'])->save();

        // INR 0.20 per coin (default). [service => [coins, revenue, girl 30%, company 70%]] in paise.
        $expected = [
            RevenueShareCalculator::CHAT => [10, 200, 60, 140],
            RevenueShareCalculator::AUDIO => [20, 400, 120, 280],
            RevenueShareCalculator::VIDEO => [40, 800, 240, 560],
        ];
        foreach ($expected as $service => [$coins, $gross, $host, $company]) {
            $this->assertSame($coins, $calculator->price($plan, $service), $service);
            $split = $calculator->split($calculator->price($plan, $service), (string) $plan->commission_percentage);
            $this->assertSame([$gross, $host, $company], [$split->grossPaise, $split->hostPaise, $split->companyPaise], $service);
        }
    }

    public function test_shares_always_add_up_to_the_revenue_and_round_to_the_nearest_paisa(): void
    {
        $calculator = app(RevenueShareCalculator::class);
        foreach ([[1, '30.00'], [7, '30.00'], [13, '33.33'], [999, '30.00'], [0, '30.00']] as [$coins, $share]) {
            $split = $calculator->split($coins, $share);
            $this->assertSame($split->grossPaise, $split->hostPaise + $split->companyPaise, "{$coins} coins at {$share}%");
        }
        // 7 coins x INR 0.20 = 140 paise; 30% = 42 paise; company 98.
        $split = $calculator->split(7, '30.00');
        $this->assertSame([140, 42, 98], [$split->grossPaise, $split->hostPaise, $split->companyPaise]);
        // 1 coin x INR 0.20 x 33.33% = 6.666 paise -> 7.
        $this->assertSame(7, $calculator->split(1, '33.33')->hostPaise);
    }

    public function test_a_saved_coin_value_is_used_and_a_snapshot_wins_over_both(): void
    {
        $calculator = app(RevenueShareCalculator::class);
        $this->assertSame(200_000, $calculator->coinValueMicroInr());

        DB::table('coin_revenue_setting_revisions')->insert([
            'setting_key' => 'coin.inr_per_coin', 'category' => 'coin_economy', 'setting_value' => '0.250000', 'data_type' => 'decimal',
            'effective_from' => now()->subMinute(), 'is_active' => true, 'change_reason' => 'Test.', 'created_at' => now(),
        ]);
        $this->assertSame(250_000, $calculator->coinValueMicroInr());
        $this->assertSame(75, $calculator->split(10, '30.00')->hostPaise);
        // A call keeps the value it started with.
        $this->assertSame(60, $calculator->split(10, '30.00', 200_000)->hostPaise);
    }

    public function test_bad_input_is_refused(): void
    {
        $calculator = app(RevenueShareCalculator::class);
        foreach ([fn () => $calculator->split(10, '130.00'), fn () => $calculator->split(-1, '30.00'), fn () => $calculator->split(PHP_INT_MAX, '30.00')] as $bad) {
            try {
                $bad();
                $this->fail('Expected the split to be refused.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_an_unreadable_saved_coin_value_stops_paid_services_instead_of_guessing(): void
    {
        DB::table('coin_revenue_setting_revisions')->insert([
            'setting_key' => 'coin.inr_per_coin', 'category' => 'coin_economy', 'setting_value' => '.5', 'data_type' => 'decimal',
            'effective_from' => now()->subMinute(), 'is_active' => true, 'change_reason' => 'Legacy odd value.', 'created_at' => now(),
        ]);

        $this->expectException(RuntimeException::class);
        app(RevenueShareCalculator::class)->coinValueMicroInr();
    }
}
