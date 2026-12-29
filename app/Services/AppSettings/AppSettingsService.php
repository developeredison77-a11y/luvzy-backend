<?php

declare(strict_types=1);

namespace App\Services\AppSettings;

use App\Models\AppSetting;
use App\Models\PushDevice;
use Illuminate\Support\Facades\Cache;

/**
 * The public app-status payload, cached for 60 seconds (memoized per process) and forgotten when an administrator saves a section.
 * The same array feeds the public endpoint and the access middleware, so what clients see is what the server enforces.
 */
final class AppSettingsService
{
    public const CACHE_KEY = 'app-settings:public:v2';

    /** Finite so a read racing a save cannot keep a stale payload; save still forgets it after commit. */
    public const CACHE_TTL_SECONDS = 60;

    public const SUGGESTION_CACHE_KEY = 'app-settings:installed-version-suggestion:v1';

    private const SUGGESTION_TTL_SECONDS = 300;

    private const SUGGESTION_DAYS = 30;

    private const SUGGESTION_MIN_MEMBERS = 3;

    /** Share of all recently seen members a version needs, so a few colluding accounts cannot win in a big fleet. */
    private const SUGGESTION_MIN_SHARE = 0.05;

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

    /**
     * The version below which the app is blocked (426 and the update screen). The update type decides:
     * - switched off: null, no version checking at all;
     * - optional: null, nobody is blocked (older apps only get the Update / Later prompt);
     * - mandatory: the latest version, or the minimum one when no latest version is set.
     */
    public static function effectiveMinimum(array $update): ?string
    {
        if (array_key_exists('enabled', $update) && $update['enabled'] === false) {
            return null;
        }
        if (($update['mode'] ?? null) !== AppSetting::UPDATE_MANDATORY) {
            return null;
        }

        return self::targetVersion($update['latest_version'] ?? null, $update['minimum_version'] ?? null);
    }

    /** The version an older app is asked to update to: the latest one, else the minimum one. Null when neither is set. */
    public static function targetVersion(mixed $latest, mixed $minimum): ?string
    {
        foreach ([$latest, $minimum] as $version) {
            if (is_string($version) && $version !== '') {
                return $version;
            }
        }

        return null;
    }

    /**
     * The highest strict x.y.z versionName reported by at least max(3, 5% of all members with a versioned device) distinct
     * members, counting devices seen in the last 30 days. Only a suggestion for the admin form. app_version is
     * member-controlled, so a few colluding accounts cannot win in a big fleet and one member can never set it alone.
     * Cached for 5 minutes.
     *
     * @return array{version: string, members: int}|null
     */
    public function installedVersionSuggestion(): ?array
    {
        $found = Cache::remember(self::SUGGESTION_CACHE_KEY, self::SUGGESTION_TTL_SECONDS, function (): array {
            $best = null;
            $since = now()->subDays(self::SUGGESTION_DAYS);
            $total = (int) PushDevice::query()
                ->whereNotNull('app_version')
                ->where('last_seen_at', '>=', $since)
                ->distinct()
                ->count('user_id');
            $required = max(self::SUGGESTION_MIN_MEMBERS, (int) ceil(self::SUGGESTION_MIN_SHARE * $total));
            $rows = PushDevice::query()
                ->whereNotNull('app_version')
                ->where('last_seen_at', '>=', $since)
                ->groupBy('app_version')
                ->havingRaw('COUNT(DISTINCT user_id) >= ?', [$required])
                ->selectRaw('app_version, COUNT(DISTINCT user_id) as members')
                ->get();
            foreach ($rows as $row) {
                $version = (string) $row->app_version;
                if (preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}$/', $version) === 1 && ($best === null || version_compare($version, $best['version'], '>'))) {
                    $best = ['version' => $version, 'members' => (int) $row->members];
                }
            }

            return ['suggestion' => $best];
        });

        return $found['suggestion'];
    }

    private function build(AppSetting $row): array
    {
        $maintenance = fn (bool $enabled): array => [
            'enabled' => $enabled,
            'title' => $row->maintenance_title,
            'description' => $row->maintenance_description,
            'restore_message' => $row->maintenance_restore_message,
        ];

        $updateEnabled = (bool) $row->android_update_enabled;
        $mode = $row->android_update_mode === AppSetting::UPDATE_MANDATORY ? AppSetting::UPDATE_MANDATORY : AppSetting::UPDATE_OPTIONAL;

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
                    'enabled' => $updateEnabled,
                    // Nulled when switched off so older app builds, which do not know `enabled`, show nothing either.
                    // Optional: latest_version is the version offered (latest, else minimum) and minimum_version is null,
                    // because an optional update never blocks; older builds read it the same way.
                    'latest_version' => match (true) {
                        ! $updateEnabled => null,
                        $mode === AppSetting::UPDATE_MANDATORY => $row->android_latest_version,
                        default => self::targetVersion($row->android_latest_version, $row->android_min_version),
                    },
                    'minimum_version' => $updateEnabled && $mode === AppSetting::UPDATE_MANDATORY ? $row->android_min_version : null,
                    'mode' => $mode,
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
