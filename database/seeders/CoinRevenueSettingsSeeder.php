<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\CoinRevenueSettingRevision;
use Illuminate\Database\Seeder;

final class CoinRevenueSettingsSeeder extends Seeder
{
    public function run(): void
    {
        $defaults = [
            ['coin.inr_per_coin', 'coin_economy', '0.200000', 'decimal'],
            ['finance.currency', 'coin_economy', 'INR', 'string'],
            ['finance.default_host_commission_percent', 'host_commission', '30.00', 'decimal'],
            ['finance.minimum_settlement_minor', 'host_commission', '50000', 'integer'],
        ];

        foreach ($defaults as [$key, $category, $value, $type]) {
            if (! CoinRevenueSettingRevision::query()->where('setting_key', $key)->exists()) {
                CoinRevenueSettingRevision::query()->create([
                    'setting_key' => $key,
                    'category' => $category,
                    'setting_value' => $value,
                    'data_type' => $type,
                    'effective_from' => now(),
                    'is_active' => true,
                    'change_reason' => 'Initial non-overwriting coin revenue settings seed.',
                ]);
            }
        }

        if (! CoinRevenueSettingRevision::query()->where('setting_key', 'gateway.razorpay')->exists()) {
            CoinRevenueSettingRevision::query()->create([
                'setting_key' => 'gateway.razorpay',
                'category' => 'payment_gateway',
                'setting_value' => json_encode([
                    'is_active' => true,
                    'fee_percent' => '2.0000',
                    'fixed_fee_minor' => 0,
                    'fee_tax_percent' => '18.00',
                    'currency_code' => 'INR',
                ], JSON_THROW_ON_ERROR),
                'data_type' => 'json',
                'effective_from' => now(),
                'is_active' => true,
                'change_reason' => 'Initial configurable Razorpay planning assumptions; reconcile against merchant invoices.',
            ]);
        }

        // Agora rates and customer-sale tax remain unset until approved provider and tax data exists.
    }
}
