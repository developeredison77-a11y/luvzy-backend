<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A payment anomaly (rule, observed count, window) with a review state. Ids and counts only. */
final class PaymentAlert extends Model
{
    public const OPEN = 'open';

    public const ACKNOWLEDGED = 'acknowledged';

    public const RESOLVED = 'resolved';

    public $timestamps = false;

    protected $fillable = [
        'user_id', 'coin_purchase_id', 'admin_user_id', 'rule', 'count', 'window_minutes', 'status', 'first_seen_at', 'last_seen_at',
        'acknowledged_by_admin_id', 'acknowledged_at', 'resolved_by_admin_id', 'resolved_at', 'resolution_note',
    ];

    protected function casts(): array
    {
        return [
            'count' => 'integer',
            'window_minutes' => 'integer',
            'first_seen_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
            'acknowledged_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
        ];
    }
}
