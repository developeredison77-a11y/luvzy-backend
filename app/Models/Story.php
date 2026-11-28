<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

final class Story extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'user_id', 'media_type', 'media_size_bytes', 'media_path', 'thumbnail_path', 'caption',
        'status', 'rejection_reason', 'approved_by', 'approved_at', 'published_at', 'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'media_size_bytes' => 'integer',
            'approved_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'hidden_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'approved_by');
    }

    public function hiddenByAdmin(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'hidden_by');
    }

    public function deletedByAdmin(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'deleted_by');
    }

    public function isHidden(): bool
    {
        return $this->hidden_at !== null;
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(StoryStatusHistory::class)->latest('created_at')->latest('id');
    }

    /** The row that recorded the most recent hide (by the system when it has no administrator). */
    public function latestHideHistory(): HasOne
    {
        return $this->hasOne(StoryStatusHistory::class)->where('to_status', StoryStatusHistory::HIDDEN)->latestOfMany();
    }

    public function reports(): HasMany
    {
        return $this->hasMany(StoryReport::class);
    }

    public function reactions(): HasMany
    {
        return $this->hasMany(StoryReaction::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(StoryComment::class);
    }

    public function views(): HasMany
    {
        return $this->hasMany(StoryView::class);
    }
}
