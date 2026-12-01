<?php

declare(strict_types=1);

namespace App\Services\Payments;

use RuntimeException;

/** New coin orders are temporarily paused for this member (see PaymentRestrictionService). Never thrown for verify, webhooks or crediting. */
final class PaymentsRestricted extends RuntimeException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct('Coin purchases are temporarily paused for this account.');
    }
}
