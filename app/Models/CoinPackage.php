<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class CoinPackage extends Model
{
    protected $fillable = [
        'code', 'name', 'coin_amount', 'bonus_coins', 'price_minor', 'currency_code',
        'is_active', 'available_from', 'available_until', 'display_order', 'promotional_label', 'is_first_purchase_only', 'image_path',
    ];

    protected function casts(): array
    {
        return [
            'coin_amount' => 'integer',
            'bonus_coins' => 'integer',
            'price_minor' => 'integer',
            'is_active' => 'boolean',
            'is_first_purchase_only' => 'boolean',
            'available_from' => 'immutable_date',
            'available_until' => 'immutable_date',
        ];
    }
}
