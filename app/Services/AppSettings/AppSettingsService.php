<?php

declare(strict_types=1);

namespace App\Services\AppSettings;

use App\Models\AppSetting;
use Illuminate\Support\Facades\Cache;

/**
 * The public app-status payload, cached for 60 seconds (memoized per process) and forgotten when an administrator saves a section.
 * The same array feeds the public endpoint and the access middleware, so what clients see is what the server enforces.
 */
final class AppSettingsService
{
    public const CACHE_KEY = 'app-settings:public:v1';

    /** Finite so a read racing a save cannot keep a stale payload; save still forgets it after commit. */
    public const CACHE_TTL_SECONDS = 60;

    /**
     * @return array{android: array{maintenance: array<string, mixed>, migration: array<string, mixed>, update: array<string, mixed>}, website: array{maintenance: array<string, mixed>, play_banner: array<string, mixed>}, updated_at: ?string}
     */
    public function payload(): array
    {
        return Cache::memo()->remember(self::CACHE_KEY, self::CACHE_TTL_SECONDS, fn (): array => $this->build(AppSetting::current()));
    }

    public function forget(): void
    {
        Cache::memo()->forget(self::CACHE_KEY);
        Cache::forget(self::CACHE_KEY);
    }

    /** The version below which the app is blocked: the latest one for a mandatory update, else the minimum. Null when there is no floor. */
    public static function effectiveMinimum(array $update): ?string
    {
        $latest = $update['latest_version'] ?? null;
        if (($update['mode'] ?? null) === AppSetting::UPDATE_MANDATORY && is_string($latest) && $latest !== '') {
            return $latest;
        }
        $minimum = $update['minimum_version'] ?? null;

        return is_string($minimum) && $minimum !== '' ? $minimum : null;
    }

    private function build(AppSetting $row): array
    {
        $maintenance = fn (bool $enabled): array => [
            'enabled' => $enabled,
            'title' => $row->maintenance_title,
            'description' => $row->maintenance_description,
            'restore_message' => $row->maintenance_restore_message,
        ];

        return [
            'android' => [
                'maintenance' => $maintenance((bool) $row->android_maintenance_enabled),
                'migration' => [
                    'enabled' => (bool) $row->migration_enabled,
                    'app_name' => $row->migration_app_name,
                    'package_id' => $row->migration_package_id,
                    'store_url' => $row->migration_store_url,
                    'title' => $row->migration_title,
                    'description' => $row->migration_description,
                ],
                'update' => [
                    'latest_version' => $row->android_latest_version,
                    'minimum_version' => $row->android_min_version,
                    'mode' => $row->android_update_mode ?: AppSetting::UPDATE_OPTIONAL,
                    'store_url' => $row->android_update_url,
                    'message' => $row->android_update_message,
                ],
            ],
            'website' => [
                'maintenance' => $maintenance((bool) $row->website_maintenance_enabled),
                'play_banner' => [
                    'enabled' => (bool) $row->website_banner_enabled,
                    'text' => $row->website_banner_text,
                    'button_text' => $row->website_banner_button_text,
                    'store_url' => $row->website_banner_url,
                ],
            ],
            'updated_at' => $row->updated_at?->toIso8601String(),
        ];
    }
}
