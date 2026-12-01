<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A finding of the payment consistency audit with a review state. Ids and amounts only. */
final class PaymentDiscrepancy extends Model
{
    public const OPEN = 'open';

    public const ACKNOWLEDGED = 'acknowledged';

    public const RESOLVED = 'resolved';

    public const CLEARED_BY_AUDIT = 'cleared_by_audit';

    public const REPAIRED = 'repaired';

    protected $fillable = [
        'type', 'coin_purchase_id', 'wallet_account_id', 'details', 'detected_at', 'last_seen_at', 'status', 'resolution',
        'resolved_by_admin_id', 'resolved_at',
        'subject_key', 'details_hash', 'reopened_at', 'resolution_history',
    ];

    protected function casts(): array
    {
        return [
            'details' => 'array',
            'detected_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
            'reopened_at' => 'immutable_datetime',
            'resolution_history' => 'array',
        ];
    }
}
