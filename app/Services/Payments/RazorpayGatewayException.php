<?php

declare(strict_types=1);

namespace App\Services\Payments;

use RuntimeException;

/** Raised when Razorpay is unreachable or rejects a request. Never carries credentials or payment payloads. */
final class RazorpayGatewayException extends RuntimeException {}
