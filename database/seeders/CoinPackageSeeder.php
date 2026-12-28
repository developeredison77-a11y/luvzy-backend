<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\CoinPackage;
use Illuminate\Database\Seeder;

/**
 * The launch catalog: one Welcome plan (first purchase only) and eleven Special plans, cheapest first.
 * Non-overwriting: a package whose code already exists is left exactly as an administrator configured it, with one
 * exception: a package that still carries its old launch name (RENAMED) gets the neutral name. Only the name changes;
 * id, code, price, coins, badge, availability and order stay, and a name an administrator chose is never touched.
 * The old starter packages (starter-100, popular-500, value-1000) are no longer seeded; the
 * 2026_12_13_000003 migration switches them off on databases that already have them.
 */
final class CoinPackageSeeder extends Seeder
{
    /** @var array<string, string> code => the old launch name replaced in 2026-12 (Google Play wording review) */
    public const RENAMED = [
        'temptation-package' => 'Temptation Package',
        'obsession-package' => 'Obsession Package',
        'red-hot-package' => 'Red Hot Package',
        'midnight-package' => 'Midnight Package',
        'irresistible-package' => 'Irresistible Package',
        'wildfire-pack' => 'Wildfire Pack',
        'desire-package' => 'Desire Package',
        'desire-ultra-pack' => 'Desire ultra pack',
        'wildfire-ultimate-package' => 'Wildfire Ultimate Package',
    ];

    public function run(): void
    {
        // [code, name, price in rupees, coins, badge, welcome plan]
        $catalog = [
            ['spark-package', 'Spark Package', 9, 99, 'Welcome offer', true],
            ['spark-plus', 'Spark plus', 99, 200, null, false],
            ['temptation-package', 'Basic Pack', 149, 300, null, false],
            ['connection-package', 'Connection Package', 199, 400, null, false],
            ['obsession-package', 'Plus Pack', 299, 600, null, false],
            ['red-hot-package', 'Value Pack', 499, 1000, 'Trending', false],
            ['midnight-package', 'Popular Pack', 899, 2000, 'Popular', false],
            ['irresistible-package', 'Super Pack', 1799, 4000, null, false],
            ['wildfire-pack', 'Mega Pack', 4499, 10000, 'Best value', false],
            ['desire-package', 'Premium Pack', 7999, 20000, null, false],
            ['desire-ultra-pack', 'Premium Ultra Pack', 23999, 60000, null, false],
            ['wildfire-ultimate-package', 'Ultimate Pack', 39999, 100000, null, false],
        ];

        foreach ($catalog as [$code, $name, $rupees, $coins, $badge, $welcome]) {
            $existing = CoinPackage::query()->where('code', $code)->first();
            if ($existing !== null) {
                if (isset(self::RENAMED[$code]) && $existing->name === self::RENAMED[$code]) {
                    CoinPackage::query()->whereKey($existing->getKey())->update(['name' => $name]);
                }

                continue;
            }

            CoinPackage::query()->create([
                'code' => $code,
                'name' => $name,
                'coin_amount' => $coins,
                'bonus_coins' => 0,
                'price_minor' => $rupees * 100,
                'currency_code' => 'INR',
                'is_active' => true,
                'available_from' => null,
                'available_until' => null,
                'promotional_label' => $badge,
                'is_first_purchase_only' => $welcome,
                // display_order is unique: 1..12 on a fresh database, appended after anything already there otherwise.
                'display_order' => ((int) CoinPackage::query()->max('display_order')) + 1,
            ]);
        }
    }
}
