<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CoinPackage;
use Database\Seeders\CoinPackageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CoinPackageSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_exactly_the_twelve_launch_packages_in_order(): void
    {
        $this->seed(CoinPackageSeeder::class);

        $packages = CoinPackage::query()->orderBy('display_order')->get();
        $this->assertSame([
            'spark-package', 'spark-plus', 'temptation-package', 'connection-package', 'obsession-package', 'red-hot-package',
            'midnight-package', 'irresistible-package', 'wildfire-pack', 'desire-package', 'desire-ultra-pack', 'wildfire-ultimate-package',
        ], $packages->pluck('code')->all());
        $this->assertSame([
            'Spark Package', 'Spark plus', 'Basic Pack', 'Connection Package', 'Plus Pack', 'Value Pack',
            'Popular Pack', 'Super Pack', 'Mega Pack', 'Premium Pack', 'Premium Ultra Pack', 'Ultimate Pack',
        ], $packages->pluck('name')->all());
        $this->assertSame([900, 9900, 14900, 19900, 29900, 49900, 89900, 179900, 449900, 799900, 2399900, 3999900], $packages->pluck('price_minor')->all());
        $this->assertSame([99, 200, 300, 400, 600, 1000, 2000, 4000, 10000, 20000, 60000, 100000], $packages->pluck('coin_amount')->all());
        $this->assertSame(['Welcome offer', null, null, null, null, 'Trending', 'Popular', null, 'Best value', null, null, null], $packages->pluck('promotional_label')->all());
        $this->assertSame(['spark-package'], $packages->where('is_first_purchase_only', true)->pluck('code')->values()->all());
        $this->assertTrue($packages->every(fn (CoinPackage $package): bool => $package->is_active && $package->currency_code === 'INR'
            && $package->bonus_coins === 0 && $package->available_from === null && $package->available_until === null));
        $this->assertSame(range(1, 12), $packages->pluck('display_order')->all());
    }

    public function test_running_it_again_keeps_admin_changes_and_adds_nothing(): void
    {
        $this->seed(CoinPackageSeeder::class);
        CoinPackage::query()->where('code', 'midnight-package')->update(['price_minor' => 12345, 'is_active' => false, 'is_first_purchase_only' => true]);

        $this->seed(CoinPackageSeeder::class);

        $this->assertSame(12, CoinPackage::query()->count());
        $midnight = CoinPackage::query()->where('code', 'midnight-package')->firstOrFail();
        $this->assertSame(12345, $midnight->price_minor);
        $this->assertFalse($midnight->is_active);
        $this->assertTrue($midnight->is_first_purchase_only);
    }

    public function test_old_launch_names_are_renamed_by_code_and_nothing_else_changes(): void
    {
        $this->seed(CoinPackageSeeder::class);
        foreach (CoinPackageSeeder::RENAMED as $code => $old) {
            CoinPackage::query()->where('code', $code)->update(['name' => $old]);
        }
        CoinPackage::query()->where('code', 'red-hot-package')->update(['promotional_label' => 'Hot', 'price_minor' => 12345, 'coin_amount' => 777, 'is_active' => false]);
        CoinPackage::query()->where('code', 'desire-package')->update(['name' => 'Admin choice']);
        $columns = ['id', 'code', 'coin_amount', 'bonus_coins', 'price_minor', 'currency_code', 'is_active', 'promotional_label', 'is_first_purchase_only', 'display_order'];
        $before = CoinPackage::query()->orderBy('id')->get($columns)->toArray();

        $this->seed(CoinPackageSeeder::class);

        $this->assertSame('Basic Pack', CoinPackage::query()->where('code', 'temptation-package')->value('name'));
        $this->assertSame('Value Pack', CoinPackage::query()->where('code', 'red-hot-package')->value('name'));
        $this->assertSame('Ultimate Pack', CoinPackage::query()->where('code', 'wildfire-ultimate-package')->value('name'));
        $this->assertSame('Admin choice', CoinPackage::query()->where('code', 'desire-package')->value('name'));
        // Badge, price, coins, active flag, order and ids are untouched.
        $this->assertSame($before, CoinPackage::query()->orderBy('id')->get($columns)->toArray());
        $this->assertSame(12, CoinPackage::query()->count());
        $this->assertSame([], array_values(array_intersect(CoinPackage::query()->pluck('name')->all(), CoinPackageSeeder::RENAMED)));
    }

    public function test_catalog_is_price_ordered_with_welcome_first_and_a_rerun_is_identical(): void
    {
        $this->seed(CoinPackageSeeder::class);
        $first = CoinPackage::query()->orderBy('id')->get()->map->getAttributes()->all();

        $this->seed(CoinPackageSeeder::class);
        $this->seed(CoinPackageSeeder::class);

        $this->assertSame($first, CoinPackage::query()->orderBy('id')->get()->map->getAttributes()->all());
        $byOrder = CoinPackage::query()->orderBy('display_order')->get();
        $this->assertSame('spark-package', $byOrder->first()->code);
        $this->assertTrue($byOrder->first()->is_first_purchase_only);
        $prices = $byOrder->pluck('price_minor')->all();
        $sorted = $prices;
        sort($sorted);
        $this->assertSame($sorted, $prices);
        $this->assertCount(12, array_unique($prices));
    }

    public function test_seeding_after_the_starter_migration_leaves_deactivated_starters_in_place(): void
    {
        foreach ([['starter-100', 1], ['popular-500', 2], ['value-1000', 3]] as [$code, $order]) {
            CoinPackage::query()->create(['code' => $code, 'name' => $code, 'coin_amount' => 10, 'bonus_coins' => 0, 'price_minor' => 200, 'currency_code' => 'INR', 'is_active' => true, 'display_order' => $order]);
        }
        (require database_path('migrations/2026_12_13_000003_deactivate_starter_coin_packages.php'))->up();

        $this->seed(CoinPackageSeeder::class);
        $this->seed(CoinPackageSeeder::class);

        $this->assertSame(15, CoinPackage::query()->count());
        $this->assertSame(0, CoinPackage::query()->whereIn('code', ['starter-100', 'popular-500', 'value-1000'])->where('is_active', true)->count());
        $this->assertSame(12, CoinPackage::query()->where('is_active', true)->count());
        $this->assertSame(range(1, 15), CoinPackage::query()->orderBy('display_order')->pluck('display_order')->all());
    }

    public function test_it_appends_after_existing_packages_without_clashing_display_orders(): void
    {
        CoinPackage::query()->create(['code' => 'admin-made', 'name' => 'Admin', 'coin_amount' => 10, 'bonus_coins' => 0, 'price_minor' => 200, 'currency_code' => 'INR', 'is_active' => true, 'display_order' => 2]);

        $this->seed(CoinPackageSeeder::class);

        $this->assertSame(array_merge([2], range(3, 14)), CoinPackage::query()->orderBy('display_order')->pluck('display_order')->all());
        $this->assertSame('spark-package', CoinPackage::query()->where('display_order', 3)->value('code'));
    }

    public function test_the_starter_deactivation_migration_only_switches_off_existing_starter_codes(): void
    {
        foreach ([['starter-100', 1], ['popular-500', 2], ['value-1000', 3], ['admin-made', 4]] as [$code, $order]) {
            CoinPackage::query()->create(['code' => $code, 'name' => $code, 'coin_amount' => 10, 'bonus_coins' => 0, 'price_minor' => 200, 'currency_code' => 'INR', 'is_active' => true, 'display_order' => $order]);
        }

        (require database_path('migrations/2026_12_13_000003_deactivate_starter_coin_packages.php'))->up();

        $this->assertSame(
            ['admin-made' => true, 'popular-500' => false, 'starter-100' => false, 'value-1000' => false],
            CoinPackage::query()->orderBy('code')->get()->mapWithKeys(fn (CoinPackage $package): array => [$package->code => $package->is_active])->all(),
        );
        $this->assertSame(4, CoinPackage::query()->count());

        // Safe on a database without the starters.
        DB::table('coin_packages')->delete();
        (require database_path('migrations/2026_12_13_000003_deactivate_starter_coin_packages.php'))->up();
        $this->assertSame(0, CoinPackage::query()->count());
    }
}
