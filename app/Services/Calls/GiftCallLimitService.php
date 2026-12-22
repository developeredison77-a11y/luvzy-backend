<?php

declare(strict_types=1);

namespace App\Services\Calls;

use App\Services\Admin\CoinRevenueSettingsService;

/**
 * The only gift limit besides balance and reserve: the most gifts one call session may carry. The default comes from
 * config; an admin revision of the setting overrides it at once.
 */
final class GiftCallLimitService
{
    public const KEY_PER_CALL = 'gifts.per_call_max_count';

    public const CATEGORY = 'call_gifts';

    public function __construct(private readonly CoinRevenueSettingsService $settings) {}

    /** Most gifts one call session may carry (admin-editable, default from config). */
    public function perCallLimit(): int
    {
        return max(1, (int) $this->settings->currentValue(self::KEY_PER_CALL, (int) config('call_gifts.per_call_max_gifts')));
    }
}
