<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Payments\RazorpayClient;
use App\Services\Payments\RazorpaySignature;
use App\Services\Payments\RazorpayWebhookProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

final class RazorpayWebhookController extends Controller
{
    public function __invoke(Request $request, RazorpayClient $razorpay, RazorpaySignature $signature, RazorpayWebhookProcessor $processor): JsonResponse
    {
        // Refuse oversized bodies before reading, hashing or decoding them.
        $maxBytes = max(1, (int) config('services.razorpay.webhook_max_bytes', 262144));
        if ((int) $request->headers->get('Content-Length', '0') > $maxBytes) {
            return response()->json(['message' => 'Webhook body too large.'], 413);
        }

        // The signature covers the exact bytes Razorpay sent, so read the raw body, never re-encoded input.
        $rawBody = $request->getContent();
        if (strlen($rawBody) > $maxBytes) {
            return response()->json(['message' => 'Webhook body too large.'], 413);
        }
        if (! $signature->verifyWebhook($rawBody, (string) $request->header('X-Razorpay-Signature'), $razorpay->webhookSecret())) {
            return response()->json(['message' => 'Invalid webhook signature.'], 400);
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            return response()->json(['message' => 'Invalid webhook payload.'], 400);
        }

        // Shape check after authenticity: a signed body without an event name and a payload object is never stored.
        $event = $payload['event'] ?? null;
        if (! is_string($event) || trim($event) === '' || mb_strlen($event) > 80 || ! is_array($payload['payload'] ?? null)) {
            return response()->json(['message' => 'Invalid webhook payload.'], 400);
        }

        $eventId = trim((string) $request->header('X-Razorpay-Event-Id'));
        if ($eventId === '' || strlen($eventId) > 120) {
            $eventId = hash('sha256', $rawBody);
        }

        // Store first, apply later: Razorpay needs a 2xx within 5 seconds, and its retries only help when we answer.
        $stored = $processor->record($eventId, $payload, hash('sha256', $rawBody));
        if ($stored->processed_at !== null) {
            return response()->json(['status' => 'duplicate']);
        }

        try {
            $processor->dispatch($stored);
        } catch (Throwable $exception) {
            // The event is already stored; reconciliation queues it again, so Razorpay must not retry for this.
            report($exception);
        }

        return response()->json(['status' => 'accepted']);
    }
}
