<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class HostCallPlanSelection extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'host_user_id', 'host_call_plan_id', 'plan_name', 'plan_slug', 'chat_message_limit',
        'chat_coins_per_package', 'audio_coins_per_minute', 'video_coins_per_minute',
        'commission_percentage', 'selected_at', 'source',
    ];

    protected function casts(): array
    {
        return [
            'chat_message_limit' => 'integer',
            'chat_coins_per_package' => 'integer',
            'audio_coins_per_minute' => 'integer',
            'video_coins_per_minute' => 'integer',
            'commission_percentage' => 'decimal:2',
            'selected_at' => 'immutable_datetime',
        ];
    }

    public function host(): BelongsTo
    {
        return $this->belongsTo(User::class, 'host_user_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(HostCallPlan::class, 'host_call_plan_id');
    }
}
