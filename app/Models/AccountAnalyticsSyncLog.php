<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class AccountAnalyticsSyncLog extends Model
{
    public const ACTIVE = ['queued', 'running'];

    protected $table = 'account_analytics_sync_logs';

    protected $fillable = [
        'provider', 'trigger', 'status', 'requested_by_admin_id', 'queued_at', 'started_at', 'finished_at', 'duration_ms',
        'window_from', 'window_to', 'records_fetched', 'api_calls', 'snapshots_written', 'error_code', 'error_message', 'meta',
    ];

    protected function casts(): array
    {
        return [
            'queued_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'duration_ms' => 'integer',
            'records_fetched' => 'integer',
            'api_calls' => 'integer',
            'snapshots_written' => 'integer',
            'meta' => 'array',
        ];
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'requested_by_admin_id');
    }

    /**
     * SyncLog shape of the frontend contract.
     *
     * @return array<string, mixed>
     */
    public function toStatusArray(): array
    {
        return [
            'id' => $this->id,
            'provider' => $this->provider,
            'trigger' => $this->trigger,
            'status' => $this->status,
            'queuedAt' => $this->queued_at?->toIso8601String(),
            'startedAt' => $this->started_at?->toIso8601String(),
            'finishedAt' => $this->finished_at?->toIso8601String(),
            'durationMs' => $this->duration_ms,
            'windowFrom' => $this->rawDate('window_from'),
            'windowTo' => $this->rawDate('window_to'),
            'recordsFetched' => (int) $this->records_fetched,
            'apiCalls' => (int) $this->api_calls,
            'snapshotsWritten' => (int) $this->snapshots_written,
            'error' => $this->error_code === null ? null : ['code' => $this->error_code, 'message' => (string) $this->error_message],
            'requestedBy' => $this->requested_by_admin_id === null ? null : ($this->requestedBy?->name),
        ];
    }

    private function rawDate(string $column): ?string
    {
        $value = $this->getRawOriginal($column);

        return $value === null ? null : substr((string) $value, 0, 10);
    }
}
