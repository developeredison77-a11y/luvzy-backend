<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class StoryReport extends Model
{
    protected $fillable = ['story_id', 'reporter_user_id', 'category', 'description', 'status', 'priority', 'assigned_admin_user_id', 'dedupe_key'];

    public function story(): BelongsTo
    {
        return $this->belongsTo(Story::class)->withTrashed();
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_user_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'assigned_admin_user_id');
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(StoryReportStatusHistory::class)->latest('created_at');
    }
}
