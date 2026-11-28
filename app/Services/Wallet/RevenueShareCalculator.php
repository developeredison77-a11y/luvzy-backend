<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use App\Models\HostCallPlan;
use App\Services\Admin\CoinRevenueSettingsService;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use RuntimeException;

/**
 * The one place that prices a paid service and splits its revenue between the host and the company. Used by chat
 * packs, audio calls and video calls (and nothing else should repeat this arithmetic):
 *
 *   price (coins)  = the host's plan: chat pack, audio per minute or video per minute
 *   revenue (INR)  = coins x coin value (Admin → Coin economy, "INR per coin")
 *   host share     = revenue x the plan's commission % (30% on every plan today), rounded half-up to the paisa
 *   company share  = revenue - host share
 *
 * Integer arithmetic only (micro-INR and hundredths of a percent), so no floating-point money.
 */
final class RevenueShareCalculator
{
    /** Coin value applied when none is saved: the same value Admin → Coin economy shows (100 coins = INR 20). */
    public const DEFAULT_INR_PER_COIN = '0.200000';

    public const CHAT = 'chat';

    public const AUDIO = 'audio';

    public const VIDEO = 'video';

    public function __construct(private readonly CoinRevenueSettingsService $settings) {}

    /** Coins the plan charges for one unit: a chat pack, or one minute of an audio or video call. */
    public function price(HostCallPlan $plan, string $service): int
    {
        return match ($service) {
            self::CHAT => (int) $plan->chat_coins_per_package,
            self::AUDIO => (int) $plan->audio_coins_per_minute,
            self::VIDEO => (int) $plan->video_coins_per_minute,
            default => throw new InvalidArgumentException("Unknown paid service [{$service}]."),
        };
    }

    /**
     * The coin value in force now, in micro-INR: the saved setting, or the default the admin page shows when none is
     * saved. A saved value that cannot be read stops paid services (nothing is charged) rather than paying hosts at a
     * guessed rate. Pass $at to read the value that was in force at that moment (reports on past charges).
     */
    public function coinValueMicroInr(?Carbon $at = null): int
    {
        $saved = $this->settings->currentValue('coin.inr_per_coin', null, $at);
        if ($saved === null || $saved === '') {
            return (int) $this->parseCoinValue(self::DEFAULT_INR_PER_COIN);
        }
        $micro = $this->parseCoinValue($saved);
        if ($micro === null) {
            report(new RuntimeException('The saved coin value (Admin → Coin economy) is not a valid amount.'));

            throw new RuntimeException('The coin value is not set correctly. Please contact support.');
        }

        return $micro;
    }

    /**
     * Split the revenue of $coins spent. Pass the coin value and host share snapshotted when the service started
     * (calls do), so later setting or plan edits never change what was already earned.
     */
    public function split(int $coins, string $hostSharePercent, ?int $coinValueMicroInr = null): RevenueSplit
    {
        if ($coins < 0) {
            throw new InvalidArgumentException('Coins cannot be negative.');
        }
        $coinValueMicroInr ??= $this->coinValueMicroInr();
        $shareHundredths = $this->percentHundredths($hostSharePercent);

        // micro-INR -> paise: / 10,000. Percent in hundredths: / 10,000. Guarded so money never becomes a float.
        if ($coinValueMicroInr < 1 || $coins > intdiv(PHP_INT_MAX - 10_000, $coinValueMicroInr)) {
            throw new InvalidArgumentException('Coin amount or value is out of range.');
        }
        $grossMicro = $coins * $coinValueMicroInr;
        if ($shareHundredths > 0 && $grossMicro > intdiv(PHP_INT_MAX - 50_000_000, $shareHundredths)) {
            throw new InvalidArgumentException('Coin amount or value is out of range.');
        }
        $gross = $this->roundDivide($grossMicro, 10_000);
        $host = $this->roundDivide($grossMicro * $shareHundredths, 10_000 * 10_000);

        return new RevenueSplit($coins, $coinValueMicroInr, $hostSharePercent, $gross, $host, $gross - $host);
    }

    private function parseCoinValue(mixed $value): ?int
    {
        if (! is_string($value) || ! preg_match('/^(0|[1-9]\d{0,8})(?:\.(\d{1,6}))?$/', $value, $matches)) {
            return null;
        }
        $micro = ((int) $matches[1]) * 1_000_000 + (int) str_pad($matches[2] ?? '', 6, '0');

        return $micro > 0 ? $micro : null;
    }

    private function percentHundredths(string $percent): int
    {
        if (! preg_match('/^(0|[1-9]\d{0,2})(?:\.(\d{1,2}))?$/', $percent, $matches)) {
            throw new InvalidArgumentException('Invalid host share percentage.');
        }
        $hundredths = ((int) $matches[1]) * 100 + (int) str_pad($matches[2] ?? '', 2, '0');
        if ($hundredths > 10_000) {
            throw new InvalidArgumentException('Host share cannot exceed 100%.');
        }

        return $hundredths;
    }

    private function roundDivide(int $numerator, int $denominator): int
    {
        return intdiv($numerator + intdiv($denominator, 2), $denominator);
    }
}
