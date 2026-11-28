<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CoinPackage;
use Database\Seeders\CoinPackageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class CoinPackageSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_adds_three_active_packages_in_order(): void
    {
        $this->seed(CoinPackageSeeder::class);

        $packages = CoinPackage::query()->orderBy('display_order')->get();
        $this->assertSame(['starter-100', 'popular-500', 'value-1000'], $packages->pluck('code')->all());
        $this->assertSame([2000, 10000, 20000], $packages->pluck('price_minor')->all());
        $this->assertTrue($packages->every(fn (CoinPackage $package): bool => $package->is_active && $package->currency_code === 'INR'));
        $this->assertSame([1, 2, 3], $packages->pluck('display_order')->all());
    }

    public function test_running_it_again_keeps_admin_changes_and_adds_nothing(): void
    {
        $this->seed(CoinPackageSeeder::class);
        CoinPackage::query()->where('code', 'popular-500')->update(['price_minor' => 12345, 'is_active' => false]);

        $this->seed(CoinPackageSeeder::class);

        $this->assertSame(3, CoinPackage::query()->count());
        $popular = CoinPackage::query()->where('code', 'popular-500')->firstOrFail();
        $this->assertSame(12345, $popular->price_minor);
        $this->assertFalse($popular->is_active);
    }

    public function test_it_appends_after_existing_packages_without_clashing_display_orders(): void
    {
        CoinPackage::query()->create(['code' => 'admin-made', 'name' => 'Admin', 'coin_amount' => 10, 'bonus_coins' => 0, 'price_minor' => 200, 'currency_code' => 'INR', 'is_active' => true, 'display_order' => 2]);

        $this->seed(CoinPackageSeeder::class);

        $this->assertSame([2, 3, 4, 5], CoinPackage::query()->orderBy('display_order')->pluck('display_order')->all());
    }
}
