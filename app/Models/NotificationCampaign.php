<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class NotificationCampaign extends Model
{
    protected $fillable = [
        'template_id', 'created_by_admin_id', 'title', 'message', 'audience_type', 'profile_type',
        'target_user_id', 'schedule_type', 'scheduled_at', 'starts_on', 'ends_on', 'daily_send_time',
        'next_run_at', 'status', 'delivered_count', 'admin_reason',
    ];

    protected function casts(): array
    {
        return ['scheduled_at' => 'immutable_datetime', 'starts_on' => 'immutable_date', 'ends_on' => 'immutable_date', 'next_run_at' => 'immutable_datetime'];
    }

    public function runs(): HasMany
    {
        return $this->hasMany(NotificationCampaignRun::class, 'campaign_id');
    }
}
