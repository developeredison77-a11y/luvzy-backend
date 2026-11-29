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

        // Local development only: 100 demo girls (Host Terms accepted) and 750 demo boys. Never in production.
        if (app()->environment('local')) {
            $this->call(DemoMembersSeeder::class);
        }
    }
}
