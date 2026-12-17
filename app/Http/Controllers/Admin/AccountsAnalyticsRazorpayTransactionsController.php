<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AccountsAnalyticsRazorpayTransactionsRequest;
use App\Models\AdminUser;
use App\Services\Admin\AccountsAnalytics\Razorpay\RazorpayTransactionsService;
use App\Services\Admin\AccountsAnalytics\Support\ProviderSyncException;
use Illuminate\Http\JsonResponse;

/** Live, read-only list of Razorpay payments (GET to Razorpay only), masked and cached for a few minutes. */
final class AccountsAnalyticsRazorpayTransactionsController extends Controller
{
    private const PUBLIC_CODES = ['not_configured', 'unreachable', 'rate_limited', 'auth_failed', 'provider_error'];

    public function __invoke(AccountsAnalyticsRazorpayTransactionsRequest $request, RazorpayTransactionsService $transactions): JsonResponse
    {
        /** @var AdminUser $admin */
        $admin = $request->user('admin');

        try {
            return response()->json($transactions->page($request->period(), $request->filters(), $admin));
        } catch (ProviderSyncException $e) {
            $code = in_array($e->errorCode(), self::PUBLIC_CODES, true) ? $e->errorCode() : 'provider_error';

            // The message is already free of credentials, URLs and response bodies.
            return response()->json(['message' => $e->getMessage(), 'code' => $code], 503);
        }
    }
}
