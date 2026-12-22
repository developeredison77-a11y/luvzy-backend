<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use RuntimeException;

/** An admin action on a referral that is not allowed in its current state. Controllers map it to HTTP 422. */
final class ReferralActionRejected extends RuntimeException
{
    public const NOT_PENDING_REVIEW = 'not_pending_review';

    public const NO_LONGER_QUALIFIES = 'no_longer_qualifies';

    public const NO_OPEN_CASE = 'no_open_case';

    public const EVALUATION_DEFERRED = 'evaluation_deferred';

    public const WALLET_INACTIVE = 'wallet_inactive';

    public const REFERRER_NOT_ELIGIBLE = 'referrer_not_eligible';

    public const RELEASE_NEEDS_PAYOUT_APPROVER = 'release_needs_payout_approver';

    public const RESOLVE_OPEN_DISPUTE_NEEDS_PAYOUT_APPROVER = 'resolve_open_dispute_needs_payout_approver';

    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reason);
    }
}
