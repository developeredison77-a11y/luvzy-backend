<?php

declare(strict_types=1);

namespace App\Services\Payments;

final class RazorpaySignature
{
    /** Checkout handler signature: HMAC_SHA256("{order_id}|{payment_id}", key_secret). */
    public function verifyPayment(string $orderId, string $paymentId, string $signature, string $keySecret): bool
    {
        if ($keySecret === '' || $signature === '') {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $orderId.'|'.$paymentId, $keySecret), $signature);
    }

    /** Webhook signature: HMAC_SHA256(raw body, webhook_secret). */
    public function verifyWebhook(string $rawBody, string $signature, string $webhookSecret): bool
    {
        if ($webhookSecret === '' || $signature === '') {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $rawBody, $webhookSecret), $signature);
    }
}
