<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class AccountAnalyticsSetting extends Model
{
    protected $table = 'account_analytics_settings';

    protected $fillable = [
        'provider', 'enabled', 'config', 'state', 'last_attempt_at', 'last_success_at', 'last_error_code',
        'last_error_message', 'consecutive_failures', 'updated_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'config' => 'array',
            'state' => 'array',
            'last_attempt_at' => 'immutable_datetime',
            'last_success_at' => 'immutable_datetime',
            'consecutive_failures' => 'integer',
        ];
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'updated_by_admin_id');
    }
}
