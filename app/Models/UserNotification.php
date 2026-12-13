<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class UserNotification extends Model
{
    protected $fillable = ['campaign_run_id', 'user_id', 'title', 'message', 'type', 'data', 'dedupe_key', 'read_at', 'template_key', 'expires_at'];

    protected function casts(): array
    {
        return ['read_at' => 'immutable_datetime', 'data' => 'array', 'expires_at' => 'immutable_datetime'];
    }

    /** Hides notifications past their `expires_at` (campaigns may set one). */
    public function scopeUnexpired(Builder $query): void
    {
        $query->where(fn (Builder $open) => $open->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(NotificationCampaignRun::class, 'campaign_run_id');
    }
}
