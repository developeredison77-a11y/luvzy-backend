<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminUser;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class DashboardAnalyticsService
{
    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function build(AdminUser $admin, array $input): array
    {
        $timezone = (string) ($input['timezone'] ?? config('app.timezone', 'UTC'));
        $now = Carbon::now($timezone);
        $period = (string) ($input['period'] ?? (isset($input['from']) || isset($input['to']) ? 'custom' : 'last_30_days'));
        $breakdown = (string) ($input['breakdown'] ?? 'daily');
        [$from, $to] = $this->range($period, $input, $now);
        $fromUtc = $from->copy()->utc();
        $toUtc = $to->copy()->utc();

        $previousDays = $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1;
        $previousTo = $from->copy()->subSecond();
        $previousFrom = $from->copy()->subDays($previousDays);
        $previousFromUtc = $previousFrom->copy()->utc();
        $previousToUtc = $previousTo->copy()->utc();

        $usersInPeriod = User::query()->whereBetween('created_at', [$fromUtc, $toUtc])->count();
        $usersInPreviousPeriod = User::query()->whereBetween('created_at', [$previousFromUtc, $previousToUtc])->count();
        $accountStatuses = User::query()->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')->orderBy('status')->pluck('total', 'status')
            ->map(static fn ($count): int => (int) $count)->all();

        $availability = [
            'activeUsers' => ['available' => false, 'reason' => 'No verified user activity events are stored. Account status is not engagement.'],
            'onlineUsers' => ['available' => false, 'reason' => 'No reliable presence heartbeat is stored.'],
            'payingUsers' => ['available' => false, 'reason' => 'Distinct paying-user, repeat-purchase and conversion cohorts are not derived yet.'],
            'payments' => ['available' => true, 'reason' => 'Paid purchases, coins sold and refunds come from stored Razorpay purchase records. Settlements, gateway fees, taxes and chargebacks are not integrated.'],
            'recognizedRevenue' => ['available' => false, 'reason' => 'Gross collections are stored, but no revenue recognition events or approved accounting split exist.'],
            'callsAndChat' => ['available' => true, 'reason' => 'Call sessions, billed minutes, coins consumed and host earnings come from stored call and wallet-ledger records. Agora provider usage and invoices are not integrated.'],
            'settlements' => ['available' => false, 'reason' => 'Withdrawal approval records do not verify payout settlement.'],
            'profit' => ['available' => false, 'reason' => 'Recognized revenue and operating costs are not available.'],
        ];

        $summary = [
            'totalUsers' => User::query()->count(),
            'newUsersInPeriod' => $usersInPeriod,
            'previousPeriodNewUsers' => $usersInPreviousPeriod,
            'newUsersChangePercent' => $usersInPreviousPeriod > 0
                ? round((($usersInPeriod - $usersInPreviousPeriod) / $usersInPreviousPeriod) * 100, 1)
                : null,
            'adminAccounts' => AdminUser::query()->count(),
            'accountStatuses' => $accountStatuses,
        ];

        return [
            'summary' => $summary,
            'registrations' => $this->registrationTrend($fromUtc, $toUtc, $from, $to, $timezone, $breakdown),
            'walletLedgerTrend' => $admin->hasPermission('wallets.view')
                ? $this->walletLedgerTrend($fromUtc, $toUtc, $from, $to, $timezone, $breakdown)
                : null,
            'availability' => $availability,
            'filters' => [
                'period' => $period,
                'breakdown' => $breakdown,
                'metric' => (string) ($input['metric'] ?? 'revenue'),
                'paymentStatus' => (string) ($input['payment_status'] ?? 'all'),
                'timezone' => $timezone,
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
            ],
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'timezone' => $timezone],
            'comparison' => [
                'from' => $previousFrom->toDateString(),
                'to' => $previousTo->toDateString(),
            ],
            'generatedAt' => $now->toIso8601String(),
        ];
    }

    /** @param array<string, mixed> $input
     * @return array{Carbon, Carbon}
     */
    private function range(string $period, array $input, Carbon $now): array
    {
        $today = $now->copy()->startOfDay();

        return match ($period) {
            'today' => [$today, $now->copy()->endOfDay()],
            'yesterday' => [$today->copy()->subDay(), $today->copy()->subSecond()],
            'last_7_days' => [$today->copy()->subDays(6), $now->copy()->endOfDay()],
            'last_30_days' => [$today->copy()->subDays(29), $now->copy()->endOfDay()],
            'this_month' => [$today->copy()->startOfMonth(), $now->copy()->endOfDay()],
            'last_month' => [$today->copy()->startOfMonth()->subMonth(), $today->copy()->startOfMonth()->subSecond()],
            'last_3_months' => [$today->copy()->subDays(89), $now->copy()->endOfDay()],
            'last_6_months' => [$today->copy()->subDays(179), $now->copy()->endOfDay()],
            'this_year' => [$today->copy()->startOfYear(), $now->copy()->endOfDay()],
            'custom' => [Carbon::parse((string) $input['from'], $now->timezone)->startOfDay(), Carbon::parse((string) $input['to'], $now->timezone)->endOfDay()],
            default => [$today->copy()->subDays(29), $now->copy()->endOfDay()],
        };
    }

    /** @return list<array{bucket: string, label: string, registrations: int}> */
    private function registrationTrend(Carbon $fromUtc, Carbon $toUtc, Carbon $from, Carbon $to, string $timezone, string $breakdown): array
    {
        $offset = $this->wholeHourOffset($timezone, $fromUtc, $toUtc, $breakdown);
        $hours = $this->hourlyBuckets(User::query(), 'created_at', $fromUtc, $toUtc, $offset);
        $totals = [];

        foreach ($hours as $hour => $count) {
            $key = $this->bucket($this->localMoment((string) $hour, $offset, $timezone), $breakdown);
            $totals[$key] = ($totals[$key] ?? 0) + $count;
        }

        return array_map(static fn (array $point): array => [
            'bucket' => $point['bucket'], 'label' => $point['label'], 'registrations' => $totals[$point['bucket']] ?? 0,
        ], $this->timeline($from, $to, $breakdown));
    }

    /** @return list<array{assetType: string, unitCode: string, points: list<array{bucket: string, label: string, credits: int, debits: int, creditedUnits: string, debitedUnits: string}>}> */
    private function walletLedgerTrend(Carbon $fromUtc, Carbon $toUtc, Carbon $from, Carbon $to, string $timezone, string $breakdown): array
    {
        $query = DB::table('wallet_ledger_entries as entry')
            ->join('wallet_accounts as account', 'account.id', '=', 'entry.wallet_account_id')
            ->whereBetween('entry.created_at', [$fromUtc, $toUtc]);
        $offset = $this->wholeHourOffset($timezone, $fromUtc, $toUtc, $breakdown);
        $expression = $this->bucketExpression('entry.created_at', $offset);
        $rows = $query->selectRaw("{$expression} as hour_utc, account.asset_type, account.unit_code, entry.direction, SUM(entry.units) as units, COUNT(*) as entry_count")
            ->groupBy('hour_utc', 'account.asset_type', 'account.unit_code', 'entry.direction')
            ->orderBy('account.asset_type')->orderBy('account.unit_code')->orderBy('hour_utc')->get();
        $groups = [];

        foreach ($rows as $row) {
            $key = $this->bucket($this->localMoment((string) $row->hour_utc, $offset, $timezone), $breakdown);
            $groupKey = $row->asset_type.'|'.$row->unit_code;
            $groups[$groupKey]['assetType'] = (string) $row->asset_type;
            $groups[$groupKey]['unitCode'] = (string) $row->unit_code;
            $groups[$groupKey]['points'][$key] ??= ['credits' => 0, 'debits' => 0, 'creditedUnits' => '0', 'debitedUnits' => '0'];
            if (in_array($row->direction, ['credit', 'debit'], true)) {
                $groups[$groupKey]['points'][$key][$row->direction.'s'] += (int) $row->entry_count;
                $unitKey = $row->direction === 'credit' ? 'creditedUnits' : 'debitedUnits';
                $groups[$groupKey]['points'][$key][$unitKey] = $this->addUnsigned(
                    $groups[$groupKey]['points'][$key][$unitKey],
                    (string) $row->units,
                );
            }
        }

        $timeline = $this->timeline($from, $to, $breakdown);
        $result = [];
        foreach ($groups as $group) {
            $points = array_map(static fn (array $point): array => [
                'bucket' => $point['bucket'], 'label' => $point['label'],
                'credits' => $group['points'][$point['bucket']]['credits'] ?? 0,
                'debits' => $group['points'][$point['bucket']]['debits'] ?? 0,
                'creditedUnits' => $group['points'][$point['bucket']]['creditedUnits'] ?? '0',
                'debitedUnits' => $group['points'][$point['bucket']]['debitedUnits'] ?? '0',
            ], $timeline);
            $result[] = ['assetType' => $group['assetType'], 'unitCode' => $group['unitCode'], 'points' => $points];
        }

        return $result;
    }

    /** @return array<string, int> */
    private function hourlyBuckets(Builder $query, string $column, Carbon $from, Carbon $to, ?int $offsetHours = null): array
    {
        $expression = $this->bucketExpression($column, $offsetHours);

        return (clone $query)->whereBetween($column, [$from, $to])
            ->selectRaw("{$expression} as hour_utc, COUNT(*) as total")
            ->groupBy('hour_utc')->orderBy('hour_utc')->pluck('total', 'hour_utc')
            ->map(static fn ($count): int => (int) $count)->all();
    }

    /**
     * Whole-hour UTC offset of the reporting timezone when it holds for the whole range (no DST change, no 30/45
     * minute zone) and the breakdown is not hourly, so rows can be grouped by local day in SQL. Null keeps the
     * quarter-hour path.
     */
    private function wholeHourOffset(string $timezone, Carbon $fromUtc, Carbon $toUtc, string $breakdown): ?int
    {
        if ($breakdown === 'hourly') {
            return null;
        }

        try {
            $zone = new \DateTimeZone($timezone);
        } catch (\Throwable) {
            return null;
        }

        $transitions = $zone->getTransitions($fromUtc->getTimestamp(), $toUtc->getTimestamp());
        if (! is_array($transitions) || count($transitions) !== 1) {
            return null;
        }

        $offset = $zone->getOffset($fromUtc);

        return $offset % 3600 === 0 ? intdiv($offset, 3600) : null;
    }

    private function bucketExpression(string $column, ?int $offsetHours): string
    {
        if ($offsetHours === null) {
            return $this->quarterHourExpression($column);
        }

        $shift = sprintf('%+d', $offsetHours);

        return DB::connection()->getDriverName() === 'sqlite'
            ? "date({$column}, '{$shift} hours')"
            : "DATE_FORMAT(DATE_ADD({$column}, INTERVAL {$offsetHours} HOUR), '%Y-%m-%d')";
    }

    /** Local moment for a grouped key: a UTC quarter-hour, or (with an offset) an already local Y-m-d day. */
    private function localMoment(string $key, ?int $offsetHours, string $timezone): Carbon
    {
        return $offsetHours === null
            ? Carbon::createFromFormat('Y-m-d H:i:s', $key, 'UTC')->setTimezone($timezone)
            : Carbon::createFromFormat('Y-m-d', $key, $timezone)->startOfDay();
    }

    private function quarterHourExpression(string $column): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m-%d %H:', {$column}) || printf('%02d:00', CAST(strftime('%M', {$column}) AS INTEGER) / 15 * 15)"
            : "DATE_FORMAT({$column}, CONCAT('%Y-%m-%d %H:', LPAD(FLOOR(MINUTE({$column}) / 15) * 15, 2, '0'), ':00'))";
    }

    /** @return list<array{bucket: string, label: string}> */
    private function timeline(Carbon $from, Carbon $to, string $breakdown): array
    {
        $cursor = match ($breakdown) {
            'hourly' => $from->copy()->startOfDay(),
            'weekly' => $from->copy()->startOfWeek(),
            'monthly' => $from->copy()->startOfMonth(),
            default => $from->copy()->startOfDay(),
        };
        $end = $breakdown === 'hourly' && $to->isToday()
            ? Carbon::now($to->timezone)
            : $to->copy()->endOfDay();
        $points = [];
        while ($cursor->lte($end)) {
            $points[] = ['bucket' => $this->bucket($cursor, $breakdown), 'label' => $this->label($cursor, $breakdown)];
            $cursor = match ($breakdown) {
                'hourly' => $cursor->addHour(),
                'weekly' => $cursor->addWeek(),
                'monthly' => $cursor->addMonthNoOverflow(),
                default => $cursor->addDay(),
            };
        }

        return $points;
    }

    private function bucket(Carbon $date, string $breakdown): string
    {
        return match ($breakdown) {
            'hourly' => $date->format('Y-m-d H:00 P'),
            'weekly' => $date->copy()->startOfWeek()->toDateString(),
            'monthly' => $date->format('Y-m'),
            default => $date->toDateString(),
        };
    }

    private function label(Carbon $date, string $breakdown): string
    {
        return match ($breakdown) {
            'hourly' => $date->format('d M H:00 T'),
            'weekly' => $date->copy()->startOfWeek()->format('d M'),
            'monthly' => $date->format('M Y'),
            default => $date->format('d M'),
        };
    }

    private function addUnsigned(string $left, string $right): string
    {
        $left = ltrim($left, '0') ?: '0';
        $right = ltrim($right, '0') ?: '0';
        $carry = 0;
        $result = '';
        $leftIndex = strlen($left) - 1;
        $rightIndex = strlen($right) - 1;

        while ($leftIndex >= 0 || $rightIndex >= 0 || $carry > 0) {
            $sum = ($leftIndex >= 0 ? (int) $left[$leftIndex--] : 0)
                + ($rightIndex >= 0 ? (int) $right[$rightIndex--] : 0)
                + $carry;
            $result = (string) ($sum % 10).$result;
            $carry = intdiv($sum, 10);
        }

        return $result;
    }
}
