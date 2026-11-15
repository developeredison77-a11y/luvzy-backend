<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class StoryReportStatusHistory extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['story_report_id', 'admin_user_id', 'from_status', 'to_status', 'reason'];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(StoryReport::class, 'story_report_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'admin_user_id');
    }
}
