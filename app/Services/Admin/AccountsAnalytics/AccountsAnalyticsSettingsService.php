<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics;

use App\Models\AccountAnalyticsSetting;
use App\Models\AdminUser;
use App\Services\Admin\AccountsAnalytics\Support\ProviderSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Per-provider switches, non-secret config overrides, sync state and health counters. Rows are created on first use. */
final class AccountsAnalyticsSettingsService
{
    /** State key holding the time of the last settings save by an admin. */
    public const SETTINGS_CHANGED_AT = 'settings_changed_at';

    public function for(string $provider): ProviderSettings
    {
        $row = $this->row($provider);
        $defaults = $this->defaults($provider);

        return new ProviderSettings(
            provider: $provider,
            enabled: (bool) $row->enabled,
            config: self::mergeConfig($defaults, (array) ($row->config ?? [])),
            state: (array) ($row->state ?? []),
            lastAttemptAt: $row->last_attempt_at,
            lastSuccessAt: $row->last_success_at,
            lastErrorCode: $row->last_error_code,
            lastErrorMessage: $row->last_error_message,
            consecutiveFailures: (int) $row->consecutive_failures,
            // Only an admin's settings save sets this; sync bookkeeping touches the row's updated_at every run.
            updatedAt: self::settingsChangedAt($row->state),
            updatedBy: $row->updated_by_admin_id === null ? null : $row->updatedBy?->name,
        );
    }

    private static function settingsChangedAt(mixed $state): ?CarbonImmutable
    {
        $value = is_array($state) ? ($state[self::SETTINGS_CHANGED_AT] ?? null) : null;
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Saves the switch and the config overrides. Unknown config keys are dropped; only values that differ from the
     * provider defaults are stored, so a later change of a default still reaches providers that never customised it.
     *
     * @param  array<string, mixed>  $config
     * @return array{before: array<string, mixed>, after: array<string, mixed>}
     */
    public function update(string $provider, bool $enabled, array $config, AdminUser $admin): array
    {
        $defaults = $this->defaults($provider);

        return DB::transaction(function () use ($provider, $enabled, $config, $admin, $defaults): array {
            $this->row($provider);
            $row = AccountAnalyticsSetting::query()->where('provider', $provider)->lockForUpdate()->firstOrFail();
            $before = ['enabled' => (bool) $row->enabled, 'config' => self::mergeConfig($defaults, (array) ($row->config ?? []))];

            $merged = self::mergeConfig($defaults, self::only($config, $defaults));
            $row->forceFill([
                'enabled' => $enabled,
                'config' => self::overrides($defaults, $merged),
                'updated_by_admin_id' => $admin->getKey(),
                'state' => array_replace((array) ($row->state ?? []), [self::SETTINGS_CHANGED_AT => now()->toIso8601String()]),
            ])->save();

            return ['before' => $before, 'after' => ['enabled' => $enabled, 'config' => $merged]];
        });
    }

    /**
     * Shallow-merges a patch into the stored sync state (a null value clears the key). Never put a secret in the state.
     *
     * @param  array<string, mixed>  $patch
     */
    public function mergeState(string $provider, array $patch): void
    {
        if ($patch === []) {
            return;
        }
        $this->row($provider);
        DB::transaction(static function () use ($provider, $patch): void {
            $row = AccountAnalyticsSetting::query()->where('provider', $provider)->lockForUpdate()->firstOrFail();
            $state = array_replace((array) ($row->state ?? []), $patch);
            $row->forceFill(['state' => array_filter($state, static fn (mixed $value): bool => $value !== null)])->save();
        });
    }

    public function recordAttempt(string $provider): void
    {
        $this->row($provider)->forceFill(['last_attempt_at' => now()])->save();
    }

    public function recordSuccess(string $provider): void
    {
        $this->row($provider)->forceFill([
            'last_success_at' => now(),
            'consecutive_failures' => 0,
            'last_error_code' => null,
            'last_error_message' => null,
        ])->save();
    }

    public function recordFailure(string $provider, string $code, string $message): void
    {
        $row = $this->row($provider);
        $row->forceFill([
            'consecutive_failures' => (int) $row->consecutive_failures + 1,
            'last_error_code' => mb_substr($code, 0, 60),
            'last_error_message' => mb_substr($message, 0, 300),
        ])->save();
    }

    private function row(string $provider): AccountAnalyticsSetting
    {
        $row = AccountAnalyticsSetting::query()->with('updatedBy:id,name')->where('provider', $provider)->first();
        if ($row !== null) {
            return $row;
        }
        try {
            AccountAnalyticsSetting::query()->create(['provider' => $provider, 'enabled' => true, 'consecutive_failures' => 0]);
        } catch (UniqueConstraintViolationException) {
            // Another request created it first.
        }

        return AccountAnalyticsSetting::query()->with('updatedBy:id,name')->where('provider', $provider)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function defaults(string $provider): array
    {
        return app(ProviderRegistry::class)->get($provider)->defaultConfig();
    }

    /**
     * @param  array<string, mixed>  $defaults
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function mergeConfig(array $defaults, array $overrides): array
    {
        foreach ($defaults as $key => $default) {
            if (! array_key_exists($key, $overrides)) {
                continue;
            }
            $value = $overrides[$key];
            $defaults[$key] = is_array($default) && is_array($value) && ! array_is_list($default) && ! self::isOpenMap($default)
                ? self::mergeConfig($default, $value)
                : $value;
        }

        return $defaults;
    }

    /**
     * An associative default whose values are all strings is an open map (for example Agora's field to tier map): its keys
     * are data, so a saved value replaces it whole and added or removed entries survive. Other nested defaults (ratios,
     * prices) have fixed keys and are merged key by key.
     *
     * @param  array<array-key, mixed>  $default
     */
    private static function isOpenMap(array $default): bool
    {
        if ($default === [] || array_is_list($default)) {
            return false;
        }
        foreach ($default as $item) {
            if (! is_string($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $defaults
     * @return array<string, mixed>
     */
    private static function only(array $values, array $defaults): array
    {
        $kept = [];
        foreach ($defaults as $key => $default) {
            if (! array_key_exists($key, $values)) {
                continue;
            }
            $kept[$key] = is_array($default) && is_array($values[$key]) && ! array_is_list($default) && ! self::isOpenMap($default)
                ? self::only($values[$key], $default)
                : $values[$key];
        }

        return $kept;
    }

    /**
     * @param  array<string, mixed>  $defaults
     * @param  array<string, mixed>  $merged
     * @return array<string, mixed>|null
     */
    private static function overrides(array $defaults, array $merged): ?array
    {
        $diff = [];
        foreach ($merged as $key => $value) {
            if (! array_key_exists($key, $defaults) || $defaults[$key] !== $value) {
                $diff[$key] = $value;
            }
        }

        return $diff === [] ? null : $diff;
    }
}
