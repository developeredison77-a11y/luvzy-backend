<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Wallet\CreateWalletOrderRequest;
use App\Http\Requests\Api\Wallet\RecordWalletOrderFailureRequest;
use App\Http\Requests\Api\Wallet\VerifyWalletOrderRequest;
use App\Http\Requests\Api\Wallet\WalletPageRequest;
use App\Models\CoinPurchase;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\CoinPurchaseService;
use App\Services\Payments\GooglePlay\GooglePlayClient;
use App\Services\Payments\GooglePlay\GooglePlayIdentity;
use App\Services\Payments\OrderExpired;
use App\Services\Payments\PaymentsNotConfigured;
use App\Services\Payments\PaymentsRestricted;
use App\Services\Payments\RazorpayClient;
use App\Services\Payments\RazorpayGatewayException;
use App\Services\Wallet\MemberWalletService;
use App\Support\ClientPlatform;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class WalletController extends Controller
{
    private const TYPES = [
        'coin_purchase' => 'purchase',
        'coin_purchase_refund' => 'refund',
        'coin_purchase_refund_release' => 'refund',
        'spotlight_refund' => 'refund',
        'call_minute' => 'call',
        'call_minute_reversal' => 'refund',
        'call_grace_refund' => 'refund',
        'call_gift' => 'gift',
        'chat_message_allowance' => 'chat',
        'spotlight_booking' => 'spotlight',
        'admin_adjustment' => 'adjustment',
        'referral_reward' => 'adjustment',
        'referral_reward_reversal' => 'adjustment',
    ];

    /** Catalogue keys of the ledger descriptions (shown in the reader's language at read time). */
    private const DESCRIPTION_KEYS = [
        'call_minute' => 'wallet.transactions.call_minute',
        'call_minute_reversal' => 'wallet.transactions.call_refund',
        'call_grace_refund' => 'wallet.transactions.call_grace_refund',
        'call_gift' => 'wallet.transactions.call_gift',
        'chat_message_allowance' => 'wallet.transactions.chat_messages',
        'spotlight_booking' => 'wallet.transactions.spotlight_booking',
        'spotlight_refund' => 'wallet.transactions.spotlight_refund',
        'admin_adjustment' => 'wallet.transactions.balance_adjustment',
        'referral_reward' => 'wallet.transactions.referral_reward',
        'referral_reward_reversal' => 'wallet.transactions.referral_reward_reversed',
    ];

    public function __construct(
        private readonly MemberWalletService $wallets,
        private readonly CoinPurchaseService $purchases,
        private readonly RazorpayClient $razorpay,
        private readonly GooglePlayClient $googlePlay,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $user = $this->member($request);
        $wallet = $this->wallets->coinWallet($user);

        return response()->json(['data' => [
            'balance' => (int) $wallet->balance_units,
            'unit' => 'COIN',
            'payments' => $this->paymentsPayload(ClientPlatform::fromRequest($request), $user),
        ]]);
    }

    public function packages(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->purchases->availablePackagesFor($this->member($request))->get()
            ->map(fn ($package): array => $this->purchases->packagePayload($package))->values()]);
    }

    public function transactions(WalletPageRequest $request): JsonResponse
    {
        $wallet = $this->wallets->coinWallet($this->member($request));
        $page = WalletLedgerEntry::query()->where('wallet_account_id', $wallet->getKey())
            ->orderByDesc('id')->paginate($request->perPage());

        $packageNames = CoinPurchase::query()
            ->whereIn('id', $page->getCollection()
                ->whereIn('reference_type', ['coin_purchase', 'coin_purchase_refund', 'coin_purchase_refund_release'])
                ->pluck('reference_id')->filter(fn ($id): bool => ctype_digit((string) $id))->unique()->values())
            ->pluck('package_name', 'id');

        return response()->json([
            'data' => $page->getCollection()->map(fn (WalletLedgerEntry $entry): array => [
                'id' => (string) $entry->getKey(),
                'direction' => $entry->direction,
                'coins' => $entry->units,
                'balance_after' => $entry->balance_after,
                'type' => self::TYPES[$entry->reference_type] ?? 'other',
                'description' => $this->describe($entry, $packageNames->all()),
                'created_at' => $entry->created_at?->toIso8601String(),
            ])->values(),
            'meta' => $this->meta($page),
            // Whole-wallet figures for the Wallet Insights row (not just this page).
            'summary' => [
                'total_added' => (int) WalletLedgerEntry::query()->where('wallet_account_id', $wallet->getKey())->where('direction', 'credit')->sum('units'),
                'total_spent' => (int) WalletLedgerEntry::query()->where('wallet_account_id', $wallet->getKey())->where('direction', 'debit')->sum('units'),
                'transactions' => $page->total(),
            ],
        ]);
    }

    public function createOrder(CreateWalletOrderRequest $request): JsonResponse
    {
        $user = $this->member($request);
        $platform = ClientPlatform::fromRequest($request);

        $reason = $this->razorpay->unavailableReason($platform);
        if ($reason === 'platform_disabled' || $reason === 'billing_not_enrolled') {
            return response()->json(['message' => __('errors.payments.platform_unavailable'), 'reason' => $reason], 403);
        }
        if ($reason !== null) {
            return $this->notConfigured();
        }

        try {
            $purchase = $this->purchases->createOrder(
                $user,
                (int) $request->validated('package_id'),
                (string) $request->validated('idempotency_key'),
                $platform,
                $request->validated('external_transaction_token'),
            );
        } catch (PaymentsNotConfigured) {
            return $this->notConfigured();
        } catch (PaymentsRestricted $restricted) {
            // Neutral on purpose: no rule, threshold or alert detail reaches the member.
            return response()->json(['message' => __('errors.payments.paused'), 'reason' => 'payments_paused', 'retry_after' => $restricted->retryAfter], 429)
                ->header('Retry-After', (string) $restricted->retryAfter);
        } catch (OrderExpired) {
            return response()->json(['message' => __('errors.payments.order_expired'), 'reason' => 'order_expired'], 409);
        } catch (RazorpayGatewayException) {
            return response()->json(['message' => __('errors.payments.start_failed')], 502);
        }

        return response()->json(['data' => [
            'order' => $this->purchases->orderPayload($purchase),
            'checkout' => $this->purchases->checkoutPayload($purchase, $user),
        ]], 201);
    }

    public function createDemoPurchase(CreateWalletOrderRequest $request): JsonResponse
    {
        if (! $this->demoAllowed(ClientPlatform::fromRequest($request))) {
            return response()->json(['message' => __('errors.payments.demo_unavailable')], 503);
        }

        $user = $this->member($request);
        try {
            $purchase = $this->purchases->createDemoPurchase(
                $user,
                (int) $request->validated('package_id'),
                (string) $request->validated('idempotency_key'),
            );
        } catch (PaymentsNotConfigured) {
            return response()->json(['message' => __('errors.payments.demo_unavailable')], 503);
        }

        return response()->json(['data' => [
            'order' => $this->purchases->orderPayload($purchase),
            'wallet' => ['balance' => $this->wallets->balance($user)],
        ]]);
    }

    public function verifyOrder(VerifyWalletOrderRequest $request, int $order): JsonResponse
    {
        $user = $this->member($request);
        $purchase = $this->ownedPurchase($user, $order);

        try {
            $purchase = $this->purchases->verify(
                $purchase,
                (string) $request->validated('razorpay_order_id'),
                (string) $request->validated('razorpay_payment_id'),
                (string) $request->validated('razorpay_signature'),
            );
        } catch (PaymentsNotConfigured) {
            return $this->notConfigured();
        }

        if (! $purchase->isCredited()) {
            return response()->json(['data' => ['order' => $this->purchases->orderPayload($purchase)]], 202);
        }

        return response()->json(['data' => [
            'order' => $this->purchases->orderPayload($purchase),
            'wallet' => ['balance' => $this->wallets->balance($user)],
        ]]);
    }

    public function recordFailure(RecordWalletOrderFailureRequest $request, int $order): JsonResponse
    {
        $purchase = $this->purchases->recordClientFailure(
            $this->ownedPurchase($this->member($request), $order),
            (string) $request->validated('reason'),
            $request->validated('code'),
            $request->validated('description'),
        );

        return response()->json(['data' => ['order' => $this->purchases->orderPayload($purchase)]]);
    }

    public function orders(WalletPageRequest $request): JsonResponse
    {
        $page = CoinPurchase::query()->where('user_id', $this->member($request)->getKey())
            ->orderByDesc('id')->paginate($request->perPage());

        return response()->json([
            'data' => $page->getCollection()->map(fn (CoinPurchase $purchase): array => $this->purchases->orderPayload($purchase))->values(),
            'meta' => $this->meta($page),
        ]);
    }

    public function showOrder(Request $request, int $order): JsonResponse
    {
        return response()->json(['data' => ['order' => $this->purchases->orderPayload($this->ownedPurchase($this->member($request), $order))]]);
    }

    /** Demo checkout: website only, and only while Razorpay is not accepting purchases there. */
    private function demoAllowed(string $platform): bool
    {
        return CoinPurchaseService::demoPurchasesEnabled()
            && $platform === ClientPlatform::WEBSITE
            && ! $this->razorpay->acceptsNewPayments(ClientPlatform::WEBSITE);
    }

    /** @return array<string, mixed> */
    private function paymentsPayload(string $platform, User $user): array
    {
        $base = ['mode' => $this->razorpay->mode(), 'platform' => $platform, 'play_billing' => $this->playBillingPayload($platform, $user)];

        if ($this->razorpay->acceptsNewPayments($platform)) {
            return ['enabled' => true, 'provider' => 'razorpay', 'dummy_enabled' => false, 'unavailable_reason' => null] + $base;
        }
        if ($this->demoAllowed($platform)) {
            return ['enabled' => true, 'provider' => 'demo', 'dummy_enabled' => true, 'unavailable_reason' => null] + $base;
        }

        return ['enabled' => false, 'provider' => null, 'dummy_enabled' => false, 'unavailable_reason' => $this->razorpay->unavailableReason($platform)] + $base;
    }

    /**
     * Google Play billing for the Android app only (a session request is the website, an iOS request never gets Play). Alternative billing (Razorpay inside
     * the app) is offered only while Razorpay takes app payments, Play enrolment is confirmed and it is not the sideload test path.
     *
     * obfuscated_account_id is the caller's own Play account id (an HMAC of the user id), so the app can tell its purchases from
     * those of another member on the same device; null while Play billing is off.
     *
     * @return array{enabled: bool, alternative_billing: bool, obfuscated_account_id: string|null}
     */
    private function playBillingPayload(string $platform, User $user): array
    {
        $app = $platform === ClientPlatform::ANDROID;
        $enabled = $app && $this->googlePlay->isConfigured();

        return [
            'enabled' => $enabled,
            'alternative_billing' => $app
                && $this->razorpay->acceptsNewPayments(ClientPlatform::ANDROID)
                && config('services.google_play.alternative_billing_enrolled') === true
                && ! $this->razorpay->sideloadTestCheckoutActive(),
            'obfuscated_account_id' => $enabled ? GooglePlayIdentity::accountId($user) : null,
        ];
    }

    private function member(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    private function ownedPurchase(User $user, int $id): CoinPurchase
    {
        return CoinPurchase::query()->where('user_id', $user->getKey())->findOrFail($id);
    }

    private function notConfigured(): JsonResponse
    {
        return response()->json(['message' => __('errors.payments.not_configured')], 503);
    }

    /** @param array<int|string, string> $packageNames */
    private function describe(WalletLedgerEntry $entry, array $packageNames): string
    {
        $package = $packageNames[(int) $entry->reference_id] ?? null;

        return match ($entry->reference_type) {
            'coin_purchase' => $package ? __('wallet.transactions.coin_purchase_package', ['package' => $package]) : __('wallet.transactions.coin_purchase'),
            'coin_purchase_refund', 'coin_purchase_refund_release' => $package ? __('wallet.transactions.refund_adjustment_package', ['package' => $package]) : __('wallet.transactions.refund_adjustment'),
            default => __(self::DESCRIPTION_KEYS[$entry->reference_type] ?? ($entry->direction === 'credit' ? 'wallet.transactions.coins_added' : 'wallet.transactions.coins_used')),
        };
    }

    /** @return array{current_page:int,last_page:int,per_page:int,total:int} */
    private function meta(LengthAwarePaginator $page): array
    {
        return [
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ];
    }
}
