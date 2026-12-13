<?php

declare(strict_types=1);

namespace App\Services\Calls;

use App\Services\Admin\CoinRevenueSettingsService;

/**
 * Which gift amounts are allowed.
 *
 * One maximum (`gifts.manual_max_coins`, admin-editable, default `call_gifts.manual_max_coins` = 1000) caps every gift
 * and every gift request, whether it is a quick-pick package or a typed amount. There is no package exemption: a package
 * above the maximum is hidden from the call payload and refused. The minimum, the reserve, the daily caps and the
 * request cooldown are separate rules and are not touched here.
 */
final class GiftAmountPolicy
{
    public const KEY_MANUAL_MAX = 'gifts.manual_max_coins';

    /** Upper bound an admin may set (a manual gift is never meant to be large). */
    public const MANUAL_MAX_CEILING = 10000;

    public function __construct(private readonly CoinRevenueSettingsService $settings) {}

    /** The effective maximum for any gift or request, never below the minimum gift. */
    public function manualMax(): int
    {
        $min = (int) config('call_gifts.min_coins');
        $value = (int) $this->settings->currentValue(self::KEY_MANUAL_MAX, (int) config('call_gifts.manual_max_coins'));

        return max($min, $value);
    }

    /**
     * The quick-pick packages that fit under the current maximum.
     *
     * @return list<int>
     */
    public function packages(): array
    {
        $max = $this->manualMax();

        return array_values(array_filter(
            array_map('intval', (array) config('call_gifts.packages')),
            static fn (int $package): bool => $package <= $max,
        ));
    }

    /** True when the amount is within the maximum. */
    public function allows(int $coins): bool
    {
        return $coins <= $this->manualMax();
    }

    /** The largest amount a host may request: the maximum. */
    public function requestMax(): int
    {
        return $this->manualMax();
    }
}
