<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class CoinRevenueSettingRevision extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'setting_key', 'category', 'setting_value', 'data_type', 'effective_from',
        'is_active', 'updated_by_admin_id', 'change_reason',
    ];

    protected function casts(): array
    {
        return [
            'effective_from' => 'immutable_datetime',
            'is_active' => 'boolean',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'updated_by_admin_id');
    }

    protected static function booted(): void
    {
        self::updating(static fn (): bool => false);
        self::deleting(static fn (): bool => false);
    }
}
