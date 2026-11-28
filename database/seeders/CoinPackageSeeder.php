<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\CoinPackage;
use Illuminate\Database\Seeder;

/**
 * Three starter coin packages, priced at the seeded coin value (coin.inr_per_coin = ₹0.20, so 100 coins = ₹20).
 * Non-overwriting: a package whose code already exists is left exactly as an administrator configured it.
 */
final class CoinPackageSeeder extends Seeder
{
    public function run(): void
    {
        $packages = [
            ['code' => 'starter-100', 'name' => 'Starter', 'coin_amount' => 100, 'bonus_coins' => 0, 'price_minor' => 2000, 'promotional_label' => null],
            ['code' => 'popular-500', 'name' => 'Popular', 'coin_amount' => 500, 'bonus_coins' => 50, 'price_minor' => 10000, 'promotional_label' => 'Most popular'],
            ['code' => 'value-1000', 'name' => 'Best Value', 'coin_amount' => 1000, 'bonus_coins' => 150, 'price_minor' => 20000, 'promotional_label' => 'Best value'],
        ];

        foreach ($packages as $package) {
            if (CoinPackage::query()->where('code', $package['code'])->exists()) {
                continue;
            }

            CoinPackage::query()->create([
                ...$package,
                'currency_code' => 'INR',
                'is_active' => true,
                'available_from' => null,
                'available_until' => null,
                // display_order is unique; append after anything an administrator already added.
                'display_order' => ((int) CoinPackage::query()->max('display_order')) + 1,
            ]);
        }
    }
}
