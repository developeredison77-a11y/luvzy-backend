<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class NotificationCampaignRun extends Model
{
    protected $fillable = ['campaign_id', 'scheduled_for', 'status', 'recipient_count', 'started_at', 'completed_at', 'failure_summary'];

    protected function casts(): array
    {
        return ['scheduled_for' => 'immutable_datetime', 'started_at' => 'immutable_datetime', 'completed_at' => 'immutable_datetime'];
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(NotificationCampaign::class, 'campaign_id');
    }
}
