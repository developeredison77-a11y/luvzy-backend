<?php

declare(strict_types=1);

namespace App\Services\Account;

use RuntimeException;

/** The account was not active when the closing ran (closed or suspended already, often by a concurrent request). */
final class AccountAlreadyClosed extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The account is not active.');
    }
}
