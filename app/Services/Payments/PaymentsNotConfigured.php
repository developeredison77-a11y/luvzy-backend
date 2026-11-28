<?php

declare(strict_types=1);

namespace App\Services\Payments;

use RuntimeException;

final class PaymentsNotConfigured extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(__('errors.payments.not_configured'));
    }
}
