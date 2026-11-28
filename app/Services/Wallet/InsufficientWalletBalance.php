<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use RuntimeException;

/** Raised when a member wallet debit would make the balance negative. */
final class InsufficientWalletBalance extends RuntimeException
{
    public function __construct(public readonly int $required, public readonly int $available)
    {
        parent::__construct(__('errors.wallet.insufficient_balance', ['required' => $required, 'available' => $available]));
    }
}
