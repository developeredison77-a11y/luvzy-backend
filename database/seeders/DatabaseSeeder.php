<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(AdminSeeder::class);
        $this->call(HostCallPlanSeeder::class);
        $this->call(CoinPackageSeeder::class);
        // The 16 in-call gifts (no images). Never overwrites gifts the admin changed.
        $this->call(GiftCatalogSeeder::class);
        // Coin value, host commission and the ₹500 minimum withdrawal. Never overwrites values the admin changed.
        $this->call(CoinRevenueSettingsSeeder::class);
        // The 40 default notification templates (6 automatic, 34 campaign). Never overwrites admin edits or deletions.
        $this->call(NotificationTemplateSeeder::class);

        // Local development only: 100 demo girls (Host Terms accepted) and 750 demo boys. Never in production.
        // if (app()->environment('local')) {
        //     $this->call(DemoMembersSeeder::class);
        // }
    }
}
