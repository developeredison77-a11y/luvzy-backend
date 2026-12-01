<?php

declare(strict_types=1);

/**
 * Temporary Test Mode tunnel target. Run only with:
 * php -S 127.0.0.1:8020 tool/razorpay-webhook-gateway.php
 *
 * The isolated Laravel test stack must listen on 127.0.0.1:8010. This router never serves files or proxies another path.
 */
header('Content-Type: application/json');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
    || ($_SERVER['REQUEST_URI'] ?? '') !== '/api/v1/payments/razorpay/webhook') {
    http_response_code(404);
    echo '{"message":"Not found."}';

    return;
}

$limit = 262144;
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? '0') > $limit) {
    http_response_code(413);
    echo '{"message":"Webhook body too large."}';

    return;
}

$input = fopen('php://input', 'rb');
$body = $input === false ? false : stream_get_contents($input, $limit + 1);
if ($input !== false) {
    fclose($input);
}
if ($body === false || strlen($body) > $limit) {
    http_response_code(413);
    echo '{"message":"Webhook body too large."}';

    return;
}

$headers = ['Content-Type: application/json'];
$signature = (string) ($_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '');
if (preg_match('/\A[a-f0-9]{64}\z/i', $signature) === 1) {
    $headers[] = 'X-Razorpay-Signature: '.$signature;
}
$eventId = (string) ($_SERVER['HTTP_X_RAZORPAY_EVENT_ID'] ?? '');
if (preg_match('/\A[A-Za-z0-9_:\-]{1,120}\z/', $eventId) === 1) {
    $headers[] = 'X-Razorpay-Event-Id: '.$eventId;
}

$request = curl_init('http://127.0.0.1:8010/api/v1/payments/razorpay/webhook');
if ($request === false) {
    http_response_code(503);
    echo '{"message":"Webhook unavailable."}';

    return;
}
curl_setopt_array($request, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $body,
    CURLOPT_HTTPHEADER => $headers,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT_MS => 500,
    CURLOPT_TIMEOUT_MS => 4500,
]);
$response = curl_exec($request);
$status = (int) curl_getinfo($request, CURLINFO_RESPONSE_CODE);
curl_close($request);

if ($response === false || $status < 200 || $status > 499) {
    http_response_code(503);
    echo '{"message":"Webhook unavailable."}';

    return;
}

http_response_code($status);
echo $status < 300 ? '{"status":"accepted"}' : '{"message":"Webhook rejected."}';
