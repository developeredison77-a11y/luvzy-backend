<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Notifications\AutomaticNotificationPolicy;
use Illuminate\Database\Eloquent\Model;

/** The single row of global automatic-notification switches. `master_enabled` is independent of every other flag. */
final class NotificationAutomaticSetting extends Model
{
    protected $fillable = ['master_enabled', 'boys_enabled', 'girls_enabled', 'updated_by_admin_id'];

    protected function casts(): array
    {
        return [
            'master_enabled' => 'boolean',
            'boys_enabled' => 'boolean',
            'girls_enabled' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // The automatic-notification policy caches these flags for 60 s: any change must show at once.
        self::saved(static fn () => AutomaticNotificationPolicy::flush());
    }

    public static function current(): self
    {
        return self::query()->firstOrCreate([], [
            'master_enabled' => true,
            'boys_enabled' => true,
            'girls_enabled' => true,
        ]);
    }
}
