<?php

declare(strict_types=1);

namespace App\Services\Payments;

use Razorpay\Api\Errors\SignatureVerificationError;
use Razorpay\Api\Utility;

/** HMAC checks delegated to the official SDK's stateless `Utility::verifySignature` (constant-time compare). */
final class RazorpaySignature
{
    /** Checkout handler signature: HMAC_SHA256("{order_id}|{payment_id}", key_secret). */
    public function verifyPayment(string $orderId, string $paymentId, string $signature, string $keySecret): bool
    {
        return $this->check($orderId.'|'.$paymentId, $signature, $keySecret);
    }

    /** Webhook signature: HMAC_SHA256(raw body, webhook_secret). */
    public function verifyWebhook(string $rawBody, string $signature, string $webhookSecret): bool
    {
        return $this->check($rawBody, $signature, $webhookSecret);
    }

    private function check(string $payload, string $signature, string $secret): bool
    {
        if ($secret === '' || $signature === '') {
            return false;
        }

        try {
            (new Utility)->verifySignature($payload, $signature, $secret);
        } catch (SignatureVerificationError) {
            return false;
        }

        return true;
    }
}
