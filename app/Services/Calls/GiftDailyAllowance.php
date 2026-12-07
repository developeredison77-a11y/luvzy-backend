<?php

declare(strict_types=1);

namespace App\Services\Calls;

use Carbon\CarbonImmutable;

/** What a sender may still give today: under the all-recipients cap and under the cap for one recipient. */
final readonly class GiftDailyAllowance
{
    public function __construct(
        public int $senderRemaining,
        public int $pairRemaining,
        public int $senderCap,
        public int $pairCap,
        public CarbonImmutable $resetsAt,
    ) {}

    /** The tighter remaining amount. */
    public function remaining(): int
    {
        return min($this->senderRemaining, $this->pairRemaining);
    }

    /** `pair_cap` only when it is strictly tighter; a tie reports `daily_cap`. */
    public function limit(): string
    {
        return $this->pairRemaining < $this->senderRemaining ? 'pair_cap' : 'daily_cap';
    }

    public function capCoins(): int
    {
        return $this->limit() === 'pair_cap' ? $this->pairCap : $this->senderCap;
    }
}
