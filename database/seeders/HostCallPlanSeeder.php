<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\HostCallPlan;
use Illuminate\Database\Seeder;

final class HostCallPlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            ['name' => 'Friendly', 'slug' => 'friendly', 'description' => 'Affordable introductory engagement plan.', 'chat_message_limit' => 20, 'chat_coins_per_package' => 10, 'audio_coins_per_minute' => 20, 'video_coins_per_minute' => 40, 'commission_percentage' => '30.00', 'minimum_lifetime_withdrawal_minor' => 0, 'is_active' => true, 'is_default' => true, 'sort_order' => 1],
            ['name' => 'Standard', 'slug' => 'standard', 'description' => 'Balanced pricing for regular host interactions.', 'chat_message_limit' => 20, 'chat_coins_per_package' => 15, 'audio_coins_per_minute' => 30, 'video_coins_per_minute' => 60, 'commission_percentage' => '30.00', 'minimum_lifetime_withdrawal_minor' => 2000000, 'is_active' => true, 'is_default' => false, 'sort_order' => 2],
            ['name' => 'Premium', 'slug' => 'premium', 'description' => 'Higher-rate engagement plan for established hosts.', 'chat_message_limit' => 20, 'chat_coins_per_package' => 20, 'audio_coins_per_minute' => 40, 'video_coins_per_minute' => 80, 'commission_percentage' => '30.00', 'minimum_lifetime_withdrawal_minor' => 5000000, 'is_active' => true, 'is_default' => false, 'sort_order' => 3],
        ];

        foreach ($plans as $plan) {
            $existing = HostCallPlan::withTrashed()->where('slug', $plan['slug'])->first();
            if ($existing === null) {
                // An administrator may have renamed the original default plan.
                // Preserve that configured default instead of creating a second one.
                if ($plan['is_default'] && HostCallPlan::query()
                    ->where('is_active', true)
                    ->where('is_default', true)
                    ->exists()) {
                    $plan['is_default'] = false;
                }

                HostCallPlan::query()->create($plan);
            }
        }
    }
}
