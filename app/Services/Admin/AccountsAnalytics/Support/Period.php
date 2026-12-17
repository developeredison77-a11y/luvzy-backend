<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics\Support;

use Carbon\CarbonImmutable;
use Throwable;

/** A reporting window made of whole Asia/Kolkata calendar days. */
final readonly class Period
{
    public const TIMEZONE = 'Asia/Kolkata';

    public const MIN_DATE = '2020-01-01';

    public const MAX_SPAN_DAYS = 366;

    public const DEFAULT_PRESET = 'last_30_days';

    public const PRESETS = ['today', 'yesterday', 'last_7_days', 'last_30_days', 'this_month', 'last_month', 'this_year', 'custom'];

    private function __construct(
        public string $preset,
        public CarbonImmutable $from,
        public CarbonImmutable $to,
    ) {}

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE)->startOfDay();
    }

    /** Resolves a preset (or a custom range) to IST day boundaries. Unknown input falls back to the default preset. */
    public static function fromInput(?string $preset, ?string $from = null, ?string $to = null): self
    {
        $preset = $preset === null || $preset === '' ? (($from ?? '') !== '' && ($to ?? '') !== '' ? 'custom' : self::DEFAULT_PRESET) : $preset;
        if (! in_array($preset, self::PRESETS, true)) {
            $preset = self::DEFAULT_PRESET;
        }

        $today = self::today();

        if ($preset === 'custom') {
            $start = self::parseDay($from);
            $end = self::parseDay($to);
            if ($start === null || $end === null) {
                return self::fromInput(self::DEFAULT_PRESET);
            }
            if ($end->lessThan($start)) {
                $end = $start;
            }

            return new self('custom', $start->startOfDay(), $end->endOfDay());
        }

        [$start, $end] = match ($preset) {
            'today' => [$today, $today],
            'yesterday' => [$today->subDay(), $today->subDay()],
            'last_7_days' => [$today->subDays(6), $today],
            'this_month' => [$today->startOfMonth(), $today],
            'last_month' => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()],
            'this_year' => [$today->startOfYear(), $today],
            default => [$today->subDays(29), $today],
        };

        return new self($preset, $start->startOfDay(), $end->endOfDay());
    }

    public function fromDate(): string
    {
        return $this->from->toDateString();
    }

    public function toDate(): string
    {
        return $this->to->toDateString();
    }

    public function utcStart(): CarbonImmutable
    {
        return $this->from->utc();
    }

    public function utcEnd(): CarbonImmutable
    {
        return $this->to->utc();
    }

    public function days(): int
    {
        return (int) $this->from->startOfDay()->diffInDays($this->to->startOfDay()) + 1;
    }

    /** @return list<string> Every IST day of the window, oldest first. */
    public function dates(): array
    {
        $dates = [];
        for ($day = $this->from->startOfDay(); $day->lessThanOrEqualTo($this->to); $day = $day->addDay()) {
            $dates[] = $day->toDateString();
        }

        return $dates;
    }

    /** @return array{preset: string, from: string, to: string, timezone: string, minDate: string, maxDate: string, days: int} */
    public function toArray(): array
    {
        return [
            'preset' => $this->preset,
            'from' => $this->fromDate(),
            'to' => $this->toDate(),
            'timezone' => self::TIMEZONE,
            'minDate' => self::MIN_DATE,
            'maxDate' => self::today()->toDateString(),
            'days' => $this->days(),
        ];
    }

    private static function parseDay(?string $value): ?CarbonImmutable
    {
        if ($value === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }
        try {
            $day = CarbonImmutable::createFromFormat('!Y-m-d', $value, self::TIMEZONE);
        } catch (Throwable) {
            return null;
        }

        return $day === false ? null : $day;
    }
}
