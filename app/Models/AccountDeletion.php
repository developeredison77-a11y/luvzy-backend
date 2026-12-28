<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One member's deletion request and the progress of erasing her data. One row per user, kept for retention. */
final class AccountDeletion extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ERASING = 'erasing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const SOURCE_APP = 'app';

    public const SOURCE_WEBSITE = 'website';

    public const SOURCE_LEGACY = 'legacy';

    protected $fillable = [
        'user_id', 'source', 'reason', 'violation', 'status', 'current_step', 'completed_steps', 'attempts',
        'last_error_code', 'requested_at', 'erased_at', 'retain_until', 'retention_purged_at',
    ];

    protected $attributes = ['status' => self::STATUS_PENDING, 'violation' => false, 'attempts' => 0];

    protected function casts(): array
    {
        return [
            'violation' => 'boolean',
            'completed_steps' => 'array',
            'attempts' => 'integer',
            'requested_at' => 'immutable_datetime',
            'erased_at' => 'immutable_datetime',
            'retain_until' => 'immutable_datetime',
            'retention_purged_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reregistrationBlocks(): HasMany
    {
        return $this->hasMany(AccountReregistrationBlock::class);
    }
}
