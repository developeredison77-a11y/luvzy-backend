<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics;

use App\Models\AccountAnalyticsAlert;
use App\Models\AdminUser;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Provider alerts. One row per dedupe key: raising it again only counts an occurrence, a resolved key reopens, and a
 * log line is written only when an alert opens (not on every repeat), so a long-running condition does not spam the log.
 */
final class AlertService
{
    public const SEVERITIES = ['info', 'warning', 'critical'];

    /** @param  array<string, mixed>  $context  Only numeric values are kept. */
    public function raise(string $provider, string $rule, string $dedupeKey, string $severity, string $title, string $message, array $context = []): AccountAnalyticsAlert
    {
        $severity = in_array($severity, self::SEVERITIES, true) ? $severity : 'warning';
        $context = array_filter($context, static fn (mixed $value): bool => is_int($value) || is_float($value));
        $now = now();

        $opened = false;
        $write = function () use ($provider, $rule, $dedupeKey, $severity, $title, $message, $context, $now, &$opened): AccountAnalyticsAlert {
            $opened = false;
            $alert = AccountAnalyticsAlert::query()->where('dedupe_key', $dedupeKey)->lockForUpdate()->first();
            $fields = [
                'severity' => $severity,
                'title' => mb_substr($title, 0, 160),
                'message' => mb_substr($message, 0, 500),
                'context' => $context === [] ? null : $context,
                'last_seen_at' => $now,
            ];

            if ($alert === null) {
                $opened = true;

                return AccountAnalyticsAlert::query()->create($fields + [
                    'provider' => $provider, 'rule' => $rule, 'dedupe_key' => $dedupeKey, 'status' => 'open', 'occurrences' => 1, 'first_seen_at' => $now,
                ]);
            }

            if ($alert->status === 'resolved') {
                $opened = true;
                $fields += ['status' => 'open', 'resolved_at' => null, 'acknowledged_at' => null, 'acknowledged_by_admin_id' => null];
            }
            $alert->forceFill($fields + ['occurrences' => (int) $alert->occurrences + 1])->save();

            return $alert;
        };

        try {
            $alert = DB::transaction($write);
        } catch (UniqueConstraintViolationException) {
            // Two workers raised a new key at once: the row exists now, so write again as an update.
            $alert = DB::transaction($write);
        }

        if ($opened) {
            Log::warning('Accounts analytics alert opened.', ['provider' => $provider, 'rule' => $rule, 'dedupe_key' => $dedupeKey, 'severity' => $severity]);
        }

        return $alert;
    }

    public function resolve(string $dedupeKey): void
    {
        AccountAnalyticsAlert::query()
            ->where('dedupe_key', $dedupeKey)->where('status', 'open')
            ->update(['status' => 'resolved', 'resolved_at' => now()]);
    }

    /**
     * Resolves the open alerts of one rule whose key is not wanted any more.
     *
     * @param  callable(string): bool|list<string>  $keepKeys  Keys to keep open: a list, or a callable that returns true for a key to keep.
     */
    public function resolveWhere(string $provider, string $rule, callable|array $keepKeys): void
    {
        $open = AccountAnalyticsAlert::query()->where('provider', $provider)->where('rule', $rule)->where('status', 'open')->pluck('dedupe_key');
        $stale = $open->reject(static fn (string $key): bool => is_array($keepKeys) ? in_array($key, $keepKeys, true) : (bool) $keepKeys($key))->values();
        if ($stale->isNotEmpty()) {
            AccountAnalyticsAlert::query()->whereIn('dedupe_key', $stale->all())->where('status', 'open')
                ->update(['status' => 'resolved', 'resolved_at' => now()]);
        }
    }

    /** Open alerts, most severe first. @return list<array<string, mixed>> */
    public function open(int $limit = 50): array
    {
        return AccountAnalyticsAlert::query()
            ->where('status', 'open')
            ->orderByRaw("CASE severity WHEN 'critical' THEN 0 WHEN 'warning' THEN 1 ELSE 2 END")
            ->orderByDesc('last_seen_at')->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get()
            ->map(static fn (AccountAnalyticsAlert $alert): array => $alert->toArray())
            ->all();
    }

    public function acknowledge(AccountAnalyticsAlert $alert, AdminUser $admin): void
    {
        if ($alert->acknowledged_at !== null) {
            return;
        }
        $alert->forceFill(['acknowledged_at' => now(), 'acknowledged_by_admin_id' => $admin->getKey()])->save();
    }
}
