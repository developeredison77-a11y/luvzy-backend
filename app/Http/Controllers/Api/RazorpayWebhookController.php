<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Payments\RazorpayClient;
use App\Services\Payments\RazorpaySignature;
use App\Services\Payments\RazorpayWebhookProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class RazorpayWebhookController extends Controller
{
    public function __invoke(Request $request, RazorpayClient $razorpay, RazorpaySignature $signature, RazorpayWebhookProcessor $processor): JsonResponse
    {
        // The signature covers the exact bytes Razorpay sent, so read the raw body, never re-encoded input.
        $rawBody = $request->getContent();
        if (! $signature->verifyWebhook($rawBody, (string) $request->header('X-Razorpay-Signature'), $razorpay->webhookSecret())) {
            return response()->json(['message' => 'Invalid webhook signature.'], 400);
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            return response()->json(['message' => 'Invalid webhook payload.'], 400);
        }

        $eventId = trim((string) $request->header('X-Razorpay-Event-Id'));
        if ($eventId === '' || strlen($eventId) > 120) {
            $eventId = hash('sha256', $rawBody);
        }

        if ($processor->process($eventId, $payload) === RazorpayWebhookProcessor::DEFERRED) {
            // Not applicable yet (refund before its payment was credited): non-2xx makes Razorpay deliver it again.
            return response()->json(['message' => 'The payment is not credited yet. Retry later.'], 409);
        }

        return response()->json(['status' => 'ok']);
    }
}
