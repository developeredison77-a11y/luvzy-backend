<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A per-user payment anomaly (rule, observed count, window). Ids and counts only. */
final class PaymentAlert extends Model
{
    public $timestamps = false;

    protected $fillable = ['user_id', 'coin_purchase_id', 'rule', 'count', 'window_minutes', 'first_seen_at', 'last_seen_at'];

    protected function casts(): array
    {
        return [
            'count' => 'integer',
            'window_minutes' => 'integer',
            'first_seen_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
        ];
    }
}
