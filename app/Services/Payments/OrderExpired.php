<?php

declare(strict_types=1);

namespace App\Services\Payments;

use RuntimeException;

/** A replayed purchase can no longer be paid: expired, past the order expiry age, or its package is gone. */
final class OrderExpired extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(__('errors.payments.order_expired'));
    }
}
