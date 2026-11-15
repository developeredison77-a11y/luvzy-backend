<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class AdminAuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'admin_user_id', 'action', 'subject_type', 'subject_id', 'result', 'reason',
        'before_values', 'after_values', 'ip_address', 'user_agent', 'request_id',
    ];

    protected function casts(): array
    {
        return ['before_values' => 'array', 'after_values' => 'array', 'created_at' => 'immutable_datetime'];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'admin_user_id');
    }

    protected static function booted(): void
    {
        self::updating(static fn () => false);
        self::deleting(static fn () => false);
    }
}
