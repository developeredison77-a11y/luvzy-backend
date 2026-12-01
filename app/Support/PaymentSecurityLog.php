<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Payment security warnings (signature failures, order/payment mismatches, anomalies, ledger discrepancies) go to the
 * dedicated `payments` log channel. Only allow-listed scalar context keys (ids, rule names, counts) are written, so a
 * caller can never leak a payload, contact detail or secret through this helper.
 */
final class PaymentSecurityLog
{
    private const ALLOWED = ['user_id', 'purchase_id', 'rule', 'count', 'window', 'event', 'discrepancies', 'total', 'check'];

    /** @param array<string, mixed> $context */
    public static function warning(string $message, array $context = []): void
    {
        $safe = [];
        foreach (array_intersect_key($context, array_flip(self::ALLOWED)) as $key => $value) {
            if (is_int($value) || is_float($value) || is_bool($value) || $value === null || (is_string($value) && strlen($value) <= 80)) {
                $safe[$key] = $value;
            }
        }

        try {
            Log::channel('payments')->warning($message, $safe);
        } catch (Throwable $exception) {
            // A logging problem must never affect a payment.
            report($exception);
        }
    }
}
