<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Story extends Model
{
    protected $fillable = ['user_id', 'media_type', 'media_size_bytes', 'media_path', 'caption', 'status', 'expires_at'];

    protected function casts(): array
    {
        return ['media_size_bytes' => 'integer', 'expires_at' => 'immutable_datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(StoryStatusHistory::class)->latest('created_at');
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
}
