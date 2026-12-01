<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\CoinPurchase;
use App\Models\PaymentAlert;
use App\Models\PaymentWebhookEvent;
use App\Services\Payments\PaymentConsistencyAuditService;
use App\Services\Payments\RazorpayClient;
use App\Services\Payments\RazorpayWebhookProcessor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/** Read model for the Razorpay webhook monitor. Exposes states and ids only: no payloads, secrets or key values. */
final class RazorpayOpsReportService
{
    public const PENDING_MINUTES = 5;

    public const STUCK_PROCESSING_MINUTES = 30;

    private const ERROR_PREVIEW = 120;

    public function __construct(private readonly RazorpayClient $razorpay, private readonly PaymentConsistencyAuditService $audit) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<PaymentWebhookEvent>
     */
    public function query(array $filters): Builder
    {
        return PaymentWebhookEvent::query()
            ->when($filters['type'] ?? null, fn (Builder $builder, string $type) => $builder->where('event_type', $type))
            ->when($filters['state'] ?? null, fn (Builder $builder, string $state) => $this->whereState($builder, $state))
            ->when($filters['search'] ?? null, function (Builder $builder, string $search): void {
                $builder->where(function (Builder $nested) use ($search): void {
                    foreach (['order_id', 'payment_id', 'refund_id', 'event_id'] as $index => $column) {
                        LikeSearch::where($nested, $column, $search, or: $index > 0);
                    }
                });
            })
            ->when($filters['from'] ?? null, fn (Builder $builder, string $from) => $builder->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($filters['to'] ?? null, fn (Builder $builder, string $to) => $builder->where('created_at', '<=', Carbon::parse($to)->endOfDay()));
    }

    /** @return list<string> */
    public function eventTypes(): array
    {
        return PaymentWebhookEvent::query()->distinct()->orderBy('event_type')->pluck('event_type')->filter()->values()->all();
    }

    /** @return array<string, mixed> */
    public function row(PaymentWebhookEvent $event): array
    {
        $error = $event->last_error === null ? null : (string) $event->last_error;

        return [
            'id' => $event->id,
            'eventId' => $event->event_id,
            'type' => $event->event_type,
            'orderId' => $event->order_id,
            'paymentId' => $event->payment_id,
            'refundId' => $event->refund_id,
            'purchaseId' => $event->coin_purchase_id,
            'attempts' => (int) $event->attempts,
            'result' => $event->result,
            'state' => CoinPurchaseReportService::webhookState($event),
            'lastError' => $error === null ? null : mb_strimwidth($error, 0, self::ERROR_PREVIEW, '...'),
            'receivedAt' => $event->created_at?->toISOString(),
            'processedAt' => $event->processed_at?->toISOString(),
            'failedAt' => $event->failed_at?->toISOString(),
        ];
    }

    /** @return array<string, mixed> */
    public function monitoring(): array
    {
        $mode = $this->razorpay->mode();
        $stuck = CoinPurchase::query()
            ->where('provider', 'razorpay')
            ->where('status', CoinPurchase::PROCESSING)
            ->where('created_at', '<=', now()->subMinutes(self::STUCK_PROCESSING_MINUTES))
            ->when($mode !== null, fn (Builder $builder) => $builder->where('mode', $mode));
        $last = PaymentWebhookEvent::query()->latest('created_at')->latest('id')->first();

        return [
            'pendingOverFiveMinutes' => $this->whereState(PaymentWebhookEvent::query(), 'pending')->where('created_at', '<=', now()->subMinutes(self::PENDING_MINUTES))->count(),
            'failedEvents' => $this->whereState(PaymentWebhookEvent::query(), 'failed')->count(),
            'stuckProcessing' => $stuck->count(),
            'expiredLast24h' => CoinPurchase::query()->where('status', CoinPurchase::EXPIRED)->where('updated_at', '>=', now()->subDay())->count(),
            'lastWebhookAt' => $last?->created_at?->toISOString(),
            'currentMode' => $mode,
            'ledgerDiscrepancies' => $this->ledgerDiscrepancies(),
        ];
    }

    /**
     * Counts from the last `payments:audit-consistency` run (cached; the page never scans the ledger itself).
     *
     * @return array{total: int, checkedAt: string, checks: array<string, int>}|null Null when the audit has not run yet.
     */
    private function ledgerDiscrepancies(): ?array
    {
        $last = $this->audit->last();
        if ($last === null) {
            return null;
        }

        return [
            'total' => (int) $last['total'],
            'checkedAt' => (string) $last['at'],
            'checks' => array_map(static fn (array $check): int => (int) $check['count'], $last['checks']),
        ];
    }

    /** Money received for an order that had already expired: shown in its own list so noisy rate rules never push it out. */
    public const PINNED_RULE = 'captured_after_expiry';

    /**
     * Recent payment anomaly alerts (the pinned rule excluded, see pinnedAlerts()): user id, rule, count and window only.
     *
     * @return list<array<string, mixed>>
     */
    public function alerts(): array
    {
        return $this->alertRows(PaymentAlert::query()->where('rule', '!=', self::PINNED_RULE)->where('last_seen_at', '>=', now()->subDays(7)));
    }

    /**
     * `captured_after_expiry` alerts, newest first, kept for the whole 30-day alert retention.
     *
     * @return list<array<string, mixed>>
     */
    public function pinnedAlerts(): array
    {
        return $this->alertRows(PaymentAlert::query()->where('rule', self::PINNED_RULE)->where('last_seen_at', '>=', now()->subDays(30)));
    }

    /**
     * Alerts per rule (7 days; 30 days for the pinned rule), so a rule that fired a lot cannot hide behind the 50-row lists.
     *
     * @return array<string, int>
     */
    public function alertCounts(): array
    {
        return PaymentAlert::query()
            ->where(fn (Builder $window) => $window
                ->where(fn (Builder $rate) => $rate->where('rule', '!=', self::PINNED_RULE)->where('last_seen_at', '>=', now()->subDays(7)))
                ->orWhere(fn (Builder $pinned) => $pinned->where('rule', self::PINNED_RULE)->where('last_seen_at', '>=', now()->subDays(30))))
            ->selectRaw('rule, COUNT(*) as total')->groupBy('rule')->orderBy('rule')->pluck('total', 'rule')
            ->map(static fn ($total): int => (int) $total)->all();
    }

    /**
     * @param  Builder<PaymentAlert>  $query
     * @return list<array<string, mixed>>
     */
    private function alertRows(Builder $query): array
    {
        return $query->orderByDesc('last_seen_at')->orderByDesc('id')->limit(50)->get()
            ->map(static fn (PaymentAlert $alert): array => [
                'id' => (int) $alert->id,
                'userId' => (int) $alert->user_id,
                'purchaseId' => $alert->coin_purchase_id === null ? null : (int) $alert->coin_purchase_id,
                'rule' => (string) $alert->rule,
                'count' => (int) $alert->count,
                'windowMinutes' => (int) $alert->window_minutes,
                'lastSeenAt' => $alert->last_seen_at?->toISOString(),
            ])->values()->all();
    }

    /** @return array<string, mixed> */
    public function configuration(): array
    {
        $platforms = [];
        foreach (['website', 'android', 'ios'] as $platform) {
            $platforms[] = [
                'platform' => $platform,
                'accepting' => $this->razorpay->acceptsNewPayments($platform),
                'reason' => $this->razorpay->unavailableReason($platform),
            ];
        }

        return [
            'enabled' => (bool) config('services.razorpay.enabled', false),
            'mode' => $this->razorpay->mode() ?? strtolower(trim((string) config('services.razorpay.mode', 'test'))),
            'configured' => $this->razorpay->isConfigured(),
            'webhookSecretConfigured' => $this->razorpay->webhookSecret() !== '',
            'platforms' => $platforms,
            'issues' => $this->razorpay->configurationIssues(),
        ];
    }

    /**
     * @param  Builder<PaymentWebhookEvent>  $builder
     * @return Builder<PaymentWebhookEvent>
     */
    private function whereState(Builder $builder, string $state): Builder
    {
        return match ($state) {
            'processed' => $builder->whereNotNull('processed_at'),
            'failed' => $builder->whereNull('processed_at')->whereNotNull('failed_at'),
            'deferred' => $builder->whereNull('processed_at')->whereNull('failed_at')->where('result', RazorpayWebhookProcessor::DEFERRED),
            default => $builder->whereNull('processed_at')->whereNull('failed_at')->where(fn (Builder $nested) => $nested->whereNull('result')->orWhere('result', '!=', RazorpayWebhookProcessor::DEFERRED)),
        };
    }
}
