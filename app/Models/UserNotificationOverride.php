<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One admin decision that turns an automatic notification type on or off for a single member. */
final class UserNotificationOverride extends Model
{
    protected $fillable = ['user_id', 'template_key', 'enabled', 'admin_user_id', 'reason'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
