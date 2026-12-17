<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class AccountAnalyticsAlert extends Model
{
    protected $table = 'account_analytics_alerts';

    protected $fillable = [
        'provider', 'rule', 'dedupe_key', 'severity', 'status', 'title', 'message', 'context', 'occurrences',
        'first_seen_at', 'last_seen_at', 'resolved_at', 'acknowledged_at', 'acknowledged_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'occurrences' => 'integer',
            'first_seen_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
            'acknowledged_at' => 'immutable_datetime',
        ];
    }

    public function acknowledgedBy(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'acknowledged_by_admin_id');
    }

    /**
     * Alert shape of the frontend contract.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'provider' => $this->provider,
            'rule' => $this->rule,
            'severity' => $this->severity,
            'status' => $this->status,
            'title' => $this->title,
            'message' => $this->message,
            'firstSeenAt' => $this->first_seen_at?->toIso8601String(),
            'lastSeenAt' => $this->last_seen_at?->toIso8601String(),
            'occurrences' => (int) $this->occurrences,
            'acknowledgedAt' => $this->acknowledged_at?->toIso8601String(),
        ];
    }
}
