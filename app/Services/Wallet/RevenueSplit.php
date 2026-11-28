<?php

declare(strict_types=1);

namespace App\Services\Wallet;

/**
 * How the coins a boy spent on one paid service are divided, in paise (1/100 INR).
 * hostPaise + companyPaise is always exactly grossPaise.
 */
final readonly class RevenueSplit
{
    public function __construct(
        public int $coins,
        /** Value of one coin in micro-INR (1/1,000,000 INR) used for this split. */
        public int $coinValueMicroInr,
        /** The host's share, e.g. "30.00" (from her plan). */
        public string $hostSharePercent,
        public int $grossPaise,
        public int $hostPaise,
        public int $companyPaise,
    ) {}
}
