<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class StoryReaction extends Model
{
    protected $fillable = ['story_id', 'user_id', 'reaction'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
