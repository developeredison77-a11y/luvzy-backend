<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Single-row (id 1) app version, migration, maintenance and website banner settings. Everything is off by default. */
final class AppSetting extends Model
{
    public const ROW_ID = 1;

    public const UPDATE_OPTIONAL = 'optional';

    public const UPDATE_MANDATORY = 'mandatory';

    protected $fillable = [
        'android_latest_version', 'android_min_version', 'android_update_url', 'android_update_message', 'android_update_mode', 'android_update_enabled',
        'migration_enabled', 'migration_app_name', 'migration_package_id', 'migration_store_url', 'migration_title', 'migration_description',
        'android_maintenance_enabled', 'website_maintenance_enabled', 'maintenance_title', 'maintenance_description', 'maintenance_restore_message',
        'website_banner_enabled', 'website_banner_text', 'website_banner_url', 'website_banner_button_text',
    ];

    protected function casts(): array
    {
        return [
            'android_update_enabled' => 'boolean',
            'migration_enabled' => 'boolean',
            'android_maintenance_enabled' => 'boolean',
            'website_maintenance_enabled' => 'boolean',
            'website_banner_enabled' => 'boolean',
        ];
    }

    public static function current(): self
    {
        $row = self::query()->find(self::ROW_ID);
        if ($row !== null) {
            return $row;
        }

        // The migration seeds this row; if it is missing, recreate it with everything off.
        self::query()->insertOrIgnore(['id' => self::ROW_ID, 'created_at' => now()]);

        return self::query()->findOrFail(self::ROW_ID);
    }

    public function updatedByAdmin(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'updated_by_admin_id');
    }
}
