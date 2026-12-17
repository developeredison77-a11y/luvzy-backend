<?php

declare(strict_types=1);

namespace App\Services\Auth;

use RuntimeException;
use Throwable;

final class SmsOtpDeliveryFailed extends RuntimeException
{
    public function __construct(string $message = '', int $code = 0, ?Throwable $previous = null, public readonly ?SmsSendReceipt $receipt = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
