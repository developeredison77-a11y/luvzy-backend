<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class UserReport extends Model
{
    protected $fillable = ['reporter_user_id', 'reported_user_id', 'category', 'description', 'status', 'priority', 'assigned_admin_user_id'];

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_user_id');
    }

    public function reportedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_user_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'assigned_admin_user_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(UserReportMessage::class)->orderBy('sent_at')->orderBy('id');
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(UserReportStatusHistory::class)->latest();
    }
}
