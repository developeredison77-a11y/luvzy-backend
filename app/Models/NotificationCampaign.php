<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class NotificationCampaign extends Model
{
    protected $fillable = [
        'template_id', 'created_by_admin_id', 'title', 'message', 'audience_type', 'profile_type',
        'target_user_id', 'schedule_type', 'scheduled_at', 'starts_on', 'ends_on', 'daily_send_time',
        'next_run_at', 'status', 'delivered_count', 'admin_reason',
        'title_boys', 'message_boys', 'title_girls', 'message_girls', 'image_path', 'deep_link', 'purpose', 'expires_at',
        'target_user_ids', 'audience_filters', 'quiet_hours_start', 'quiet_hours_end', 'frequency_cap_per_day', 'dedupe_hours',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'immutable_datetime',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'next_run_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'target_user_ids' => 'array',
            'audience_filters' => 'array',
            'frequency_cap_per_day' => 'integer',
            'dedupe_hours' => 'integer',
        ];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(NotificationTemplate::class, 'template_id')->withTrashed();
    }

    public function runs(): HasMany
    {
        return $this->hasMany(NotificationCampaignRun::class, 'campaign_id');
    }
}
