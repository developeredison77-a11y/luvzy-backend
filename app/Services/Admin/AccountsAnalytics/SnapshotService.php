<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics;

use App\Models\AccountAnalyticsSnapshot;
use Illuminate\Support\Facades\DB;

/** Daily provider metrics. Dates are plain Y-m-d strings (Razorpay/APITxT: IST day, Agora: UTC day). */
final class SnapshotService
{
    /**
     * Replaces one day of one source in a single transaction: the old rows of that source (and any row with one of the
     * new metric keys, because the unique key ignores the source) are deleted, then the new rows are inserted.
     *
     * @param  array<string, array{value: int|float|string, unit: string, meta?: array<string, mixed>}>  $metrics
     */
    public function replaceDay(string $provider, string $scope, string $date, string $source, array $metrics): int
    {
        return DB::transaction(function () use ($provider, $scope, $date, $source, $metrics): int {
            $day = AccountAnalyticsSnapshot::query()->where('provider', $provider)->where('scope', $scope)->where('date', $date);
            (clone $day)->where('source', $source)->delete();
            if ($metrics !== []) {
                (clone $day)->whereIn('metric', array_map('strval', array_keys($metrics)))->delete();
            }

            $now = now();
            $rows = [];
            foreach ($metrics as $metric => $data) {
                $rows[] = [
                    'provider' => $provider,
                    'scope' => $scope,
                    'date' => $date,
                    'metric' => (string) $metric,
                    'value' => $data['value'],
                    'unit' => $data['unit'],
                    'source' => $source,
                    'meta' => isset($data['meta']) ? json_encode($data['meta'], JSON_THROW_ON_ERROR) : null,
                    'synced_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                AccountAnalyticsSnapshot::query()->insert($chunk);
            }

            return count($rows);
        });
    }

    /** @param  array<string, mixed>|null  $meta */
    public function put(string $provider, string $scope, string $date, string $metric, int|float|string $value, string $unit, string $source, ?array $meta = null): void
    {
        $now = now();
        AccountAnalyticsSnapshot::query()->upsert(
            [[
                'provider' => $provider, 'scope' => $scope, 'date' => $date, 'metric' => $metric, 'value' => $value, 'unit' => $unit,
                'source' => $source, 'meta' => $meta === null ? null : json_encode($meta, JSON_THROW_ON_ERROR),
                'synced_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]],
            ['provider', 'scope', 'date', 'metric'],
            ['value', 'unit', 'source', 'meta', 'synced_at', 'updated_at'],
        );
    }

    /**
     * @param  list<string>  $metrics
     * @return array<string, array<string, float>> date => metric => value
     */
    public function series(string $provider, string $scope, array $metrics, string $fromDate, string $toDate): array
    {
        if ($metrics === []) {
            return [];
        }
        $series = [];
        AccountAnalyticsSnapshot::query()
            ->where('provider', $provider)->where('scope', $scope)
            ->whereIn('metric', $metrics)
            ->whereBetween('date', [$fromDate, $toDate])
            ->orderBy('date')
            ->toBase()
            ->get(['date', 'metric', 'value'])
            ->each(static function (object $row) use (&$series): void {
                $series[substr((string) $row->date, 0, 10)][(string) $row->metric] = (float) $row->value;
            });

        return $series;
    }

    public function latestDate(string $provider, string $scope, ?string $metricPrefix = null): ?string
    {
        $query = AccountAnalyticsSnapshot::query()->where('provider', $provider)->where('scope', $scope);
        if ($metricPrefix !== null && $metricPrefix !== '') {
            $query->whereRaw("metric LIKE ? ESCAPE '!'", [str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $metricPrefix).'%']);
        }
        $date = $query->max('date');

        return $date === null ? null : substr((string) $date, 0, 10);
    }
}
