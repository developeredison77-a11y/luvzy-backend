<?php

declare(strict_types=1);

namespace App\Services\Calls;

use App\Models\CallGift;
use App\Services\Admin\CoinRevenueSettingsService;
use Carbon\CarbonImmutable;

/**
 * Daily gift caps: coins one sender may give in a calendar day (zone `call_gifts.daily_cap_timezone`, IST), across all
 * recipients and to one recipient. Defaults come from config; an admin revision of the settings overrides them at once.
 */
final class GiftDailyCapService
{
    public const KEY_SENDER = 'gifts.daily_cap_per_sender_coins';

    public const KEY_PAIR = 'gifts.daily_cap_per_pair_coins';

    public const CATEGORY = 'call_gifts';

    public function __construct(private readonly CoinRevenueSettingsService $settings) {}

    /** @return array{sender:int,pair:int} */
    public function caps(): array
    {
        return [
            'sender' => (int) $this->settings->currentValue(self::KEY_SENDER, (int) config('call_gifts.daily_cap_per_sender_coins')),
            'pair' => (int) $this->settings->currentValue(self::KEY_PAIR, (int) config('call_gifts.daily_cap_per_pair_coins')),
        ];
    }

    /**
     * The current cap day as UTC instants: `start` (inclusive) and `resetsAt` (exclusive, the next local midnight).
     *
     * @return array{start:CarbonImmutable,resetsAt:CarbonImmutable}
     */
    public function window(?CarbonImmutable $now = null): array
    {
        $zone = (string) config('call_gifts.daily_cap_timezone');
        $start = ($now ?? CarbonImmutable::now())->setTimezone($zone)->startOfDay();

        return [
            'start' => $start->setTimezone('UTC'),
            'resetsAt' => $start->addDay()->setTimezone('UTC'),
        ];
    }

    /**
     * Coins the sender gave in the current day, in total and to the recipient. With `$lock` the read locks the rows
     * it sums (inside the gift transaction); without it the read is a plain one for display.
     *
     * @param  array{start:CarbonImmutable,resetsAt:CarbonImmutable}|null  $window  a window already computed by the caller
     * @return array{total:int,pair:int}
     */
    public function used(int $senderId, int $recipientId, bool $lock = false, ?CarbonImmutable $now = null, ?array $window = null): array
    {
        $window ??= $this->window($now);
        $query = CallGift::query()
            ->where('sender_user_id', $senderId)
            ->where('created_at', '>=', $window['start'])
            ->where('created_at', '<', $window['resetsAt'])
            ->selectRaw('COALESCE(SUM(coins), 0) as total_coins, COALESCE(SUM(CASE WHEN recipient_user_id = ? THEN coins ELSE 0 END), 0) as pair_coins', [$recipientId]);
        if ($lock) {
            $query->lockForUpdate();
        }
        $row = $query->first();

        return ['total' => (int) $row?->getAttribute('total_coins'), 'pair' => (int) $row?->getAttribute('pair_coins')];
    }

    public function allowance(int $senderId, int $recipientId, bool $lock = false, ?CarbonImmutable $now = null): GiftDailyAllowance
    {
        $caps = $this->caps();
        $window = $this->window($now);
        $used = $this->used($senderId, $recipientId, $lock, $now, $window);

        return new GiftDailyAllowance(
            senderRemaining: max(0, $caps['sender'] - $used['total']),
            pairRemaining: max(0, $caps['pair'] - $used['pair']),
            senderCap: $caps['sender'],
            pairCap: $caps['pair'],
            resetsAt: $window['resetsAt'],
        );
    }
}
