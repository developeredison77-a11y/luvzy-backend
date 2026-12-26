<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use DateTimeInterface;

/** What a referred member's eligible purchases add up to right now. Amounts are paise. */
final readonly class QualificationResult
{
    /**
     * @param  int  $qualifyingMinor  Net paid (minus refunds and pending admin refunds) of purchases without an unresolved or lost dispute.
     * @param  int  $retainedMinor  Net paid of eligible purchases except those whose dispute was lost; decides reversal.
     * @param  list<int>  $countedPurchaseIds  Purchases that add to qualifyingMinor.
     * @param  int  $lostDisputeMinor  Net paid of purchases whose dispute was lost.
     * @param  int  $refundedMinor  Refunded amount across the eligible purchases.
     * @param  bool  $hasPendingDispute  An eligible purchase has an open or closed (admin review) dispute.
     * @param  DateTimeInterface|null  $pendingDisputeChangedAt  Latest update of an eligible purchase whose dispute is open or in admin review.
     * @param  int  $playQualifyingMinor  The part of qualifyingMinor that comes from Google Play purchases.
     */
    public function __construct(
        public int $qualifyingMinor,
        public int $retainedMinor,
        public array $countedPurchaseIds,
        public int $lostDisputeMinor,
        public int $refundedMinor,
        public bool $hasPendingDispute,
        public ?DateTimeInterface $pendingDisputeChangedAt = null,
        public int $playQualifyingMinor = 0,
    ) {}
}
