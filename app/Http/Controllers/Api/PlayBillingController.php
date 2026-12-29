<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Wallet\CreateWalletOrderRequest;
use App\Http\Requests\Api\Wallet\VerifyPlayPurchaseRequest;
use App\Models\CoinPurchase;
use App\Models\User;
use App\Services\Payments\CoinPurchaseService;
use App\Services\Payments\GooglePlay\GooglePlayClient;
use App\Services\Payments\GooglePlay\GooglePlayIdentity;
use App\Services\Payments\GooglePlay\GooglePlayPurchaseService;
use App\Services\Payments\OrderExpired;
use App\Services\Payments\PaymentsNotConfigured;
use App\Services\Payments\PaymentsRestricted;
use App\Services\Wallet\MemberWalletService;
use App\Support\ClientPlatform;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Google Play Billing for coin packs: start an order (obfuscated ids for the billing flow) and verify the resulting purchase. */
final class PlayBillingController extends Controller
{
    /** Verification outcomes that end in a 422 with this reason (the purchase token is never echoed). */
    private const REFUSALS = [
        'cancelled' => 'purchase_cancelled',
        'mismatch' => 'purchase_mismatch',
        'quantity_unsupported' => 'quantity_unsupported',
        'test_purchase_refused' => 'test_purchase_refused',
        'live_purchase_refused' => 'live_purchase_refused',
        'order_closed' => 'order_closed',
    ];

    public function __construct(
        private readonly CoinPurchaseService $purchases,
        private readonly GooglePlayPurchaseService $verifier,
        private readonly GooglePlayClient $google,
        private readonly MemberWalletService $wallets,
    ) {}

    /** Play billing is for the Android app only (not the website, not iOS), and only while billing is switched on and the client is configured. */
    public static function enabledFor(Request $request, GooglePlayClient $google): bool
    {
        return ClientPlatform::fromRequest($request) === ClientPlatform::ANDROID && $google->isConfigured();
    }

    public function createOrder(CreateWalletOrderRequest $request): JsonResponse
    {
        if (! self::enabledFor($request, $this->google)) {
            return $this->disabled();
        }
        if ($request->exists('external_transaction_token')) {
            throw ValidationException::withMessages(['external_transaction_token' => [__('validation.prohibited', ['attribute' => 'external transaction token'])]]);
        }

        $user = $this->member($request);
        try {
            $purchase = $this->purchases->createPlayOrder(
                $user,
                (int) $request->validated('package_id'),
                (string) $request->validated('idempotency_key'),
            );
        } catch (PaymentsNotConfigured) {
            return response()->json(['message' => __('errors.payments.not_configured')], 503);
        } catch (PaymentsRestricted $restricted) {
            // Neutral on purpose, same as the Razorpay order endpoint.
            return response()->json(['message' => __('errors.payments.paused'), 'reason' => 'payments_paused', 'retry_after' => $restricted->retryAfter], 429)
                ->header('Retry-After', (string) $restricted->retryAfter);
        } catch (OrderExpired) {
            return response()->json(['message' => __('errors.payments.order_expired'), 'reason' => 'order_expired'], 409);
        }

        return response()->json(['data' => [
            'order' => $this->purchases->orderPayload($purchase),
            'play' => [
                'product_id' => GooglePlayIdentity::productIdFor((string) $purchase->package_code),
                'obfuscated_account_id' => GooglePlayIdentity::accountId($user),
                'obfuscated_profile_id' => GooglePlayIdentity::profileId($purchase),
            ],
        ]], 201);
    }

    public function verifyPurchase(VerifyPlayPurchaseRequest $request): JsonResponse
    {
        if (! self::enabledFor($request, $this->google)) {
            return $this->disabled();
        }
        $user = $this->member($request);

        $result = $this->verifier->verify($user, (string) $request->validated('purchase_token'), (string) $request->validated('product_id'));
        $purchase = $result['purchase'];
        // Only a row the caller owns is ever shown back.
        $order = $purchase instanceof CoinPurchase && (int) $purchase->user_id === (int) $user->getKey()
            ? ['order' => $this->purchases->orderPayload($purchase)]
            : [];
        $outcome = $result['outcome'];

        if ($outcome === 'credited') {
            return response()->json(['data' => $order + [
                'wallet' => ['balance' => $this->wallets->balance($user)],
                'consumed' => $result['consumed'],
            ]]);
        }
        if ($outcome === 'pending') {
            return response()->json(['data' => $order], 202);
        }
        if (isset(self::REFUSALS[$outcome])) {
            $reason = self::REFUSALS[$outcome];

            return response()->json(['message' => __('errors.payments.play_'.$reason), 'reason' => $reason] + $order, 422);
        }

        return response()->json(['message' => __('errors.payments.play_unavailable'), 'reason' => 'play_unavailable'], 502);
    }

    private function disabled(): JsonResponse
    {
        return response()->json(['message' => __('errors.payments.play_billing_disabled'), 'reason' => 'play_billing_disabled'], 403);
    }

    private function member(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
