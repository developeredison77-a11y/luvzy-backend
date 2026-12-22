<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use RuntimeException;

/** A referral code could not be used at sign-up. Carries no detail on purpose: the cause is never shown to the client. */
final class ReferralCodeRejected extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Referral code rejected.');
    }
}
