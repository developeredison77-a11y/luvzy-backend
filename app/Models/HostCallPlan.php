<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

final class HostCallPlan extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'name', 'slug', 'description', 'chat_message_limit', 'chat_coins_per_package',
        'audio_coins_per_minute', 'video_coins_per_minute', 'commission_percentage',
        'is_active', 'is_default', 'sort_order', 'minimum_lifetime_withdrawal_minor',
    ];

    protected function casts(): array
    {
        return [
            'chat_message_limit' => 'integer',
            'chat_coins_per_package' => 'integer',
            'audio_coins_per_minute' => 'integer',
            'video_coins_per_minute' => 'integer',
            'commission_percentage' => 'decimal:2',
            'is_active' => 'boolean',
            'is_default' => 'boolean',
            'sort_order' => 'integer',
            'minimum_lifetime_withdrawal_minor' => 'integer',
        ];
    }

    public function hosts(): HasMany
    {
        return $this->hasMany(User::class, 'host_call_plan_id');
    }

    public function selections(): HasMany
    {
        return $this->hasMany(HostCallPlanSelection::class);
    }
}
