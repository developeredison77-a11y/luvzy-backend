<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class StoryStatusHistory extends Model
{
    public const UPDATED_AT = null;

    /** Pseudo status recorded when a story is hidden from members (by the system or an administrator). */
    public const HIDDEN = 'hidden';

    protected $fillable = ['story_id', 'admin_user_id', 'from_status', 'to_status', 'reason'];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }

    public function story(): BelongsTo
    {
        return $this->belongsTo(Story::class)->withTrashed();
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'admin_user_id');
    }
}
