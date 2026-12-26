<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminUser;
use App\Models\CoinPurchase;
use App\Models\CoinPurchaseRefund;
use App\Models\PaymentWebhookEvent;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\CoinPurchaseRefundService;
use App\Services\Payments\RazorpayClient;
use App\Services\Payments\RazorpayWebhookProcessor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Read model for the admin Payments pages. Never exposes gateway secrets, raw webhook payloads or full phone numbers. */
final class CoinPurchaseReportService
{
    private const WEBHOOK_LABELS = [
        'payment.captured' => 'Payment captured',
        'order.paid' => 'Order paid',
        'payment.failed' => 'Payment failed',
        'refund.processed' => 'Refund processed',
        'refund.failed' => 'Refund failed',
        'payment.dispute.created' => 'Dispute opened',
        'payment.dispute.lost' => 'Dispute lost',
        'payment.dispute.won' => 'Dispute won',
    ];

    private const DISPUTE_LABELS = [
        'open' => 'Open',
        'under_review' => 'Under review',
        'action_required' => 'Action required',
        'won' => 'Won',
        'lost' => 'Lost',
        'closed' => 'Closed',
    ];

    private const REFUND_STATE_LABELS = [
        'failed' => 'Refund rejected by Razorpay',
        'processing' => 'Refund request in flight',
        'unknown' => 'Refund outcome unknown',
        'pending_webhook' => 'Refund accepted, pending webhook',
        'processed' => 'Refund processed',
    ];

    public function __construct(
        private readonly CoinPurchaseRefundService $refunds,
        private readonly RazorpayClient $razorpay,
    ) {}

    /** Delivery state of a stored webhook event: processed, failed, deferred (waiting on its payment) or pending. */
    public static function webhookState(PaymentWebhookEvent $event): string
    {
        if ($event->processed_at !== null) {
            return 'processed';
        }
        if ($event->failed_at !== null) {
            return 'failed';
        }

        return $event->result === RazorpayWebhookProcessor::DEFERRED ? 'deferred' : 'pending';
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<CoinPurchase>
     */
    public function query(AdminUser $admin, array $filters): Builder
    {
        $canSearchPhone = $admin->hasPermission('users.contact.view');

        return CoinPurchase::query()
            ->with('user:id,name,phone_number')
            ->when($filters['status'] ?? null, fn (Builder $builder, string $status) => $builder->where('status', $status))
            ->when($filters['mode'] ?? null, fn (Builder $builder, string $mode) => $builder->where('mode', $mode))
            ->when($filters['platform'] ?? null, fn (Builder $builder, string $platform) => $builder->where('platform', $platform))
            ->when($filters['search'] ?? null, function (Builder $builder, string $search) use ($canSearchPhone): void {
                $builder->where(function (Builder $nested) use ($search, $canSearchPhone): void {
                    LikeSearch::where($nested, 'provider_order_id', $search);
                    LikeSearch::where($nested, 'provider_payment_id', $search, or: true);
                    $nested->orWhereHas('user', function (Builder $user) use ($search, $canSearchPhone): void {
                        LikeSearch::where($user, 'name', $search);
                        if ($canSearchPhone) {
                            LikeSearch::where($user, 'phone_number', $search, or: true);
                        }
                    });
                    if (ctype_digit($search)) {
                        $nested->orWhere('id', (int) $search)->orWhere('user_id', (int) $search);
                    }
                });
            })
            ->when($filters['from'] ?? null, fn (Builder $builder, string $from) => $builder->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($filters['to'] ?? null, fn (Builder $builder, string $to) => $builder->where('created_at', '<=', Carbon::parse($to)->endOfDay()));
    }

    /**
     * Counts and amounts per status plus collected/refunded totals, for the filtered date range only.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function summary(array $filters): array
    {
        $base = CoinPurchase::query()
            ->where('provider', 'razorpay')
            ->when($filters['from'] ?? null, fn (Builder $builder, string $from) => $builder->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($filters['to'] ?? null, fn (Builder $builder, string $to) => $builder->where('created_at', '<=', Carbon::parse($to)->endOfDay()));

        $statuses = (clone $base)->selectRaw('status, COUNT(*) as purchases, SUM(amount_minor) as amount_minor')->groupBy('status')->get()
            ->map(static fn ($row): array => ['status' => (string) $row->status, 'purchases' => (int) $row->purchases, 'amountMinor' => (int) $row->amount_minor])->values();
        $credited = (clone $base)->whereIn('status', CoinPurchase::CREDITED_STATUSES);

        return [
            'statuses' => $statuses,
            'grossMinor' => (int) (clone $credited)->sum('amount_minor'),
            'refundedMinor' => (int) (clone $credited)->sum('refunded_minor'),
            'coinsSold' => (int) (clone $credited)->sum('total_coins'),
        ];
    }

    public static function isGooglePlay(CoinPurchase $purchase): bool
    {
        return $purchase->provider === CoinPurchase::PROVIDER_GOOGLE_PLAY;
    }

    private static function providerLabel(CoinPurchase $purchase): string
    {
        return match ($purchase->provider) {
            CoinPurchase::PROVIDER_GOOGLE_PLAY => 'Google Play',
            'razorpay' => 'Razorpay',
            default => ucfirst(str_replace('_', ' ', (string) $purchase->provider)),
        };
    }

    /** @return array<string, mixed> */
    public function row(CoinPurchase $purchase): array
    {
        return [
            'id' => $purchase->id,
            'userId' => $purchase->user_id,
            'userName' => $purchase->user ? ($purchase->user->name ?: 'Unnamed user') : null,
            'phone' => PhoneMask::mask($purchase->user?->phone_number),
            'packageName' => $purchase->package_name,
            'totalCoins' => $purchase->total_coins,
            'amountMinor' => $purchase->amount_minor,
            'currency' => $purchase->currency,
            'refundedMinor' => $purchase->refunded_minor,
            'status' => $purchase->status,
            'mode' => $purchase->mode,
            'platform' => $purchase->platform,
            'providerLabel' => self::providerLabel($purchase),
            'isGooglePlay' => self::isGooglePlay($purchase),
            'orderId' => $purchase->provider_order_id,
            'paymentId' => $purchase->provider_payment_id,
            'createdAt' => $purchase->created_at?->toISOString(),
            'paidAt' => $purchase->paid_at?->toISOString(),
        ];
    }

    /** @return array<string, mixed> */
    public function detail(CoinPurchase $purchase, AdminUser $admin): array
    {
        $purchase->loadMissing('user:id,name,phone_number,status');
        $refunds = $this->refunds->refundsFor($purchase);
        $events = $this->webhookEvents($purchase);
        $ledger = WalletLedgerEntry::query()
            ->whereIn('reference_type', ['coin_purchase', 'coin_purchase_refund', 'coin_purchase_refund_release'])
            ->where('reference_id', (string) $purchase->getKey())
            ->orderBy('id')->get();

        return [
            'purchase' => $this->row($purchase) + [
                'provider' => $purchase->provider,
                'package' => [
                    'id' => $purchase->coin_package_id,
                    'code' => $purchase->package_code,
                    'name' => $purchase->package_name,
                    'coins' => $purchase->coin_amount,
                    'bonusCoins' => $purchase->bonus_coins,
                    'totalCoins' => $purchase->total_coins,
                ],
                'failureCode' => $purchase->failure_code,
                'failureReason' => $purchase->failure_reason,
                'failureSource' => $purchase->failure_source,
                'duplicatePaymentIds' => $purchase->duplicate_payment_ids ?? [],
                'disputeId' => $purchase->dispute_id,
                'disputeStatus' => $purchase->dispute_status,
                'disputeLabel' => $purchase->dispute_status === null ? null : (self::DISPUTE_LABELS[$purchase->dispute_status] ?? $purchase->dispute_status),
                'reconciledAt' => $purchase->reconciled_at?->toISOString(),
                'reconcileAttempts' => (int) $purchase->reconcile_attempts,
                'playReportStatus' => $purchase->play_report_status,
                'disputedAt' => $purchase->disputed_at?->toISOString(),
                'coinsClawedBack' => $purchase->coins_clawed_back,
                'clawbackShortfall' => $purchase->clawback_shortfall,
                'refundableMinor' => $this->refunds->refundableMinor($purchase, $refunds),
                'playConsumedAt' => $purchase->play_consumed_at?->toISOString(),
                // Boolean only: neither the purchase token nor its hash ever leaves the server.
                'purchaseTokenStored' => $purchase->play_purchase_token_hash !== null && $purchase->play_purchase_token_hash !== '',
                'userStatus' => $purchase->user?->status,
                'updatedAt' => $purchase->updated_at?->toISOString(),
            ],
            'refunds' => $refunds->map(fn (CoinPurchaseRefund $refund): array => [
                'id' => $refund->id,
                'amountMinor' => $refund->amount_minor,
                'reason' => $refund->reason,
                'state' => $refund->displayState($purchase),
                'providerRefundId' => $refund->provider_refund_id,
                'failureMessage' => $refund->failure_message,
                'admin' => $refund->admin?->name ?? 'Removed administrator',
                'createdAt' => $refund->created_at?->toISOString(),
            ])->values(),
            'webhookEvents' => $events->map(static fn (PaymentWebhookEvent $event): array => [
                'id' => $event->id,
                'type' => $event->event_type,
                'receivedAt' => $event->created_at?->toISOString(),
                'result' => $event->result,
                'attempts' => (int) $event->attempts,
                'state' => self::webhookState($event),
            ])->values(),
            'timeline' => $this->timeline($purchase, $refunds, $events),
            'ledger' => $ledger->map(static fn (WalletLedgerEntry $entry): array => [
                'id' => $entry->id,
                'direction' => $entry->direction,
                'units' => $entry->units,
                'balanceAfter' => $entry->balance_after,
                'referenceType' => $entry->reference_type,
                'reason' => $entry->reason,
                'createdAt' => $entry->created_at?->toISOString(),
            ])->values(),
            'refundPendingWebhook' => $refunds->contains(fn (CoinPurchaseRefund $refund): bool => $refund->displayState($purchase) === 'pending_webhook'),
            'can' => [
                'refund' => ! self::isGooglePlay($purchase) && $admin->hasPermission('payments.refund'),
                'viewUser' => $admin->hasPermission('users.view'),
                'gatewayConfigured' => $this->refunds->isConfigured(),
                'reconcile' => ! self::isGooglePlay($purchase) && $admin->hasPermission('payments.reconcile'),
                'reconcileAvailable' => ! self::isGooglePlay($purchase) && $this->razorpay->isConfigured() && ($purchase->mode === null || $purchase->mode === $this->razorpay->mode()),
            ],
        ];
    }

    /** @return Collection<int, PaymentWebhookEvent> */
    private function webhookEvents(CoinPurchase $purchase): Collection
    {
        // Rows stored since queued processing carry lookup columns and a nested payload; older rows use the flat paths.
        $conditions = [
            'coin_purchase_id' => $purchase->getKey(),
            'order_id' => $purchase->provider_order_id,
            'payment_id' => $purchase->provider_payment_id,
            'payload->payment->order_id' => $purchase->provider_order_id,
            'payload->order->id' => $purchase->provider_order_id,
            'payload->payment->id' => $purchase->provider_payment_id,
            'payload->refund->payment_id' => $purchase->provider_payment_id,
            'payload->dispute->payment_id' => $purchase->provider_payment_id,
        ];
        $conditions = array_filter($conditions, static fn (string|int|null $value): bool => $value !== null && $value !== '');
        if ($conditions === []) {
            return collect();
        }

        return PaymentWebhookEvent::query()
            ->where(function (Builder $query) use ($conditions): void {
                foreach ($conditions as $path => $value) {
                    $query->orWhere($path, $value);
                }
            })
            ->orderBy('id')->limit(50)->get();
    }

    /**
     * @param  Collection<int, CoinPurchaseRefund>  $refunds
     * @param  Collection<int, PaymentWebhookEvent>  $events
     * @return list<array{at: string|null, label: string, detail: string|null, tone: string}>
     */
    private function timeline(CoinPurchase $purchase, Collection $refunds, Collection $events): array
    {
        $items = [[
            'at' => $purchase->created_at?->toISOString(),
            'label' => 'Order created',
            'detail' => self::isGooglePlay($purchase)
                ? ($purchase->provider_payment_id ? 'Google Play order '.$purchase->provider_payment_id : 'Google Play purchase awaiting verification')
                : ($purchase->provider_order_id ? 'Razorpay order '.$purchase->provider_order_id : 'No Razorpay order was attached'),
            'tone' => 'neutral',
        ]];

        foreach ($events as $event) {
            $refund = $event->payload['payload']['refund']['entity'] ?? $event->payload['refund'] ?? null;
            $refund = is_array($refund) ? $refund : [];
            $detail = 'Result: '.($event->result ?? 'not processed yet');
            if ($refund !== []) {
                $detail .= ' · refund '.($refund['id'] ?? '—').' · '.(int) ($refund['amount'] ?? 0).' paise';
            }
            $items[] = [
                'at' => $event->created_at?->toISOString(),
                'label' => 'Webhook · '.(self::WEBHOOK_LABELS[$event->event_type] ?? $event->event_type),
                'detail' => $detail,
                'tone' => in_array($event->event_type, ['payment.failed', 'refund.failed', 'payment.dispute.created', 'payment.dispute.lost'], true) ? 'danger' : ($event->event_type === 'payment.dispute.won' ? 'success' : 'neutral'),
            ];
        }

        if ($purchase->failure_reason !== null && ! $purchase->isCredited()) {
            // Anything the member's app reported is unverified, so it is labelled apart from gateway-confirmed failures.
            $memberReported = $purchase->failure_source === 'member';
            $items[] = [
                'at' => $purchase->updated_at?->toISOString(),
                'label' => $memberReported ? 'Payment failure reported by member' : 'Payment failure recorded',
                'detail' => trim(($purchase->failure_code ? $purchase->failure_code.' · ' : '').$purchase->failure_reason),
                'tone' => $memberReported ? 'warning' : 'danger',
            ];
        }

        if ($purchase->disputed_at !== null) {
            $items[] = [
                'at' => $purchase->disputed_at->toISOString(),
                'label' => 'Payment dispute · '.($purchase->dispute_status ?? 'open'),
                'detail' => 'Razorpay dispute '.($purchase->dispute_id ?? '—').'. No coins or earnings were moved automatically.',
                'tone' => $purchase->dispute_status === 'won' ? 'success' : 'danger',
            ];
        }

        foreach ($purchase->duplicate_payment_ids ?? [] as $duplicateId) {
            $items[] = [
                'at' => $purchase->updated_at?->toISOString(),
                'label' => 'Additional payment received',
                'detail' => 'Payment '.$duplicateId.' was made for an order already paid; review for a manual refund.',
                'tone' => 'warning',
            ];
        }

        if ($purchase->paid_at !== null) {
            $items[] = [
                'at' => $purchase->paid_at->toISOString(),
                'label' => 'Paid · coins credited',
                'detail' => $purchase->total_coins.' coins credited to the member wallet',
                'tone' => 'success',
            ];
        }

        foreach ($refunds as $refund) {
            $state = $refund->displayState($purchase);
            $items[] = [
                'at' => $refund->created_at?->toISOString(),
                'label' => self::REFUND_STATE_LABELS[$state].' · '.($refund->admin?->name ?? 'Removed administrator'),
                'detail' => $refund->amount_minor.' paise'.($refund->provider_refund_id ? ' · '.$refund->provider_refund_id : '').($refund->failure_message ? ' · '.$refund->failure_message : ''),
                'tone' => in_array($state, ['failed', 'unknown'], true) ? 'danger' : ($state === 'processed' ? 'success' : 'warning'),
            ];
        }

        if ($purchase->coins_clawed_back > 0 || $purchase->clawback_shortfall > 0) {
            $items[] = [
                'at' => $purchase->updated_at?->toISOString(),
                'label' => 'Coin clawback applied',
                'detail' => $purchase->coins_clawed_back.' coins clawed back'.($purchase->clawback_shortfall > 0 ? ' · '.$purchase->clawback_shortfall.' coins short (already spent)' : ''),
                'tone' => $purchase->clawback_shortfall > 0 ? 'warning' : 'neutral',
            ];
        }

        usort($items, static fn (array $a, array $b): int => strcmp((string) $a['at'], (string) $b['at']));

        return $items;
    }
}
