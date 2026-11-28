<?php

declare(strict_types=1);

namespace App\Services\Payments;

use RuntimeException;

/** Raised when a refund request may or may not have reached Razorpay (timeout, 5xx, unreadable reply). */
final class RazorpayRefundOutcomeUnknown extends RuntimeException {}
