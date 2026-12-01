<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\CoinPurchase;
use App\Models\CoinPurchaseRefund;
use App\Models\PaymentWebhookEvent;
use App\Services\Payments\RazorpayClient;
use App\Services\Payments\RazorpayReconciliationService;
use App\Services\Payments\RazorpayWebhookProcessor;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class ReconcileRazorpayPayments extends Command
{
    protected $signature = 'payments:reconcile-razorpay {--limit=50 : Maximum purchases (and stuck webhook events) handled per run} {--budget=240 : Seconds after which no further purchase is started}';

    protected $description = 'Settle or expire unpaid Razorpay coin orders and re-queue stuck webhook events';

    public function handle(RazorpayClient $razorpay, RazorpayReconciliationService $reconciliation, RazorpayWebhookProcessor $webhooks): int
    {
        $lock = Cache::lock('payments:reconcile-razorpay', 900);
        if (! $lock->get()) {
            $this->info('Reconciliation is already running.');

            return self::SUCCESS;
        }

        try {
            if (! $razorpay->isConfigured()) {
                $this->warn('Razorpay is not configured; nothing was reconciled.');

                return self::SUCCESS;
            }

            $limit = max(1, (int) $this->option('limit'));
            $deadline = now()->addSeconds(max(1, (int) $this->option('budget')));
            $this->reconcilePurchases($razorpay, $reconciliation, $limit, $deadline);
            $this->reconcileRefunds($razorpay, $reconciliation, $limit, $deadline);
            $this->requeueEvents($webhooks, $limit);

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }

    private function reconcilePurchases(RazorpayClient $razorpay, RazorpayReconciliationService $reconciliation, int $limit, CarbonInterface $deadline): void
    {
        $purchases = CoinPurchase::query()
            ->where('provider', 'razorpay')
            // Legacy rows created before the mode column existed have no mode.
            ->where(fn (Builder $mode) => $mode->where('mode', $razorpay->mode())->orWhereNull('mode'))
            ->whereNotNull('provider_order_id')
            // EXPIRED rows stay in: an authorized payment is never captured, but a payment captured on the
            // gateway side (dashboard auto-capture) must still be found and credited.
            ->whereIn('status', [CoinPurchase::CREATED, CoinPurchase::PROCESSING, CoinPurchase::FAILED, CoinPurchase::EXPIRED])
            ->where('created_at', '>=', now()->subDays(30))
            ->where('created_at', '<=', now()->subMinutes(2))
            ->orderByRaw('reconciled_at IS NULL DESC')
            ->orderBy('reconciled_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $counts = [];
        $handled = 0;
        foreach ($purchases as $purchase) {
            if (now()->gte($deadline)) {
                // Stay well inside the lock: the next run continues, oldest-reconciled first.
                $this->warn('Time budget reached; '.($purchases->count() - $handled).' purchases left for the next run.');
                break;
            }
            $handled++;
            try {
                $outcome = $reconciliation->reconcilePurchase($purchase);
            } catch (Throwable $exception) {
                // Purchase id and exception class only: gateway messages and payloads stay out of the logs.
                logger()->warning('Razorpay reconciliation failed for a purchase.', ['purchase_id' => $purchase->getKey(), 'exception' => $exception::class]);
                $outcome = 'error';
            }
            $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
        }

        $this->info('Reconciled '.$handled.' purchases: '.($counts === [] ? 'none' : json_encode($counts)));
    }

    /** Refund requests no webhook settled within 5 minutes: ask Razorpay for their state (current mode only). */
    private function reconcileRefunds(RazorpayClient $razorpay, RazorpayReconciliationService $reconciliation, int $limit, CarbonInterface $deadline): void
    {
        $refunds = CoinPurchaseRefund::query()
            ->whereIn('status', RazorpayReconciliationService::OPEN_REFUND_STATUSES)
            ->where('updated_at', '<=', now()->subMinutes(5))
            ->whereHas('purchase', fn (Builder $purchase) => $purchase
                ->where('provider', 'razorpay')
                ->whereNotNull('provider_payment_id')
                ->where(fn (Builder $mode) => $mode->where('mode', $razorpay->mode())->orWhereNull('mode')))
            ->orderBy('updated_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $counts = [];
        $handled = 0;
        foreach ($refunds as $refund) {
            if (now()->gte($deadline)) {
                $this->warn('Time budget reached; '.($refunds->count() - $handled).' refunds left for the next run.');
                break;
            }
            $handled++;
            try {
                $outcome = $reconciliation->reconcileRefund($refund);
            } catch (Throwable $exception) {
                logger()->warning('Razorpay refund reconciliation failed.', ['refund_id' => $refund->getKey(), 'exception' => $exception::class]);
                $outcome = 'error';
            }
            $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
        }

        $this->info('Reconciled '.$handled.' refunds: '.($counts === [] ? 'none' : json_encode($counts)));
    }

    private function requeueEvents(RazorpayWebhookProcessor $webhooks, int $limit): void
    {
        $events = PaymentWebhookEvent::query()
            ->where('provider', 'razorpay')
            ->whereNull('processed_at')
            ->whereNull('failed_at')
            ->where('created_at', '<=', now()->subMinutes(5))
            ->where('attempts', '<', 12)
            // Not touched lately: a job that is retrying (every attempt updates the row) is already queued.
            ->where('updated_at', '<=', now()->subMinutes(10))
            // Mode mismatches wait for an admin replay, they are never retried automatically.
            ->where(fn (Builder $result) => $result->whereNull('result')->orWhere('result', '!=', RazorpayWebhookProcessor::MODE_MISMATCH))
            ->orderBy('id')
            ->limit($limit)
            ->get();

        // Every attempt and every release rewrites updated_at, so a row idle longer than the longest backoff (1 h) plus the
        // job timeout (1 min) has no live job: any unique lock still held for it was orphaned (lost job, flushed worker)
        // and would swallow re-queues for the full 8 h lock, so it is released first.
        $orphanedBefore = now()->subHours(2);
        $queued = 0;
        foreach ($events as $event) {
            try {
                if ($event->updated_at !== null && $event->updated_at->lte($orphanedBefore)) {
                    $webhooks->redispatch($event);
                } else {
                    $webhooks->dispatch($event);
                }
                $queued++;
            } catch (Throwable $exception) {
                logger()->warning('Could not re-queue a Razorpay webhook event.', ['event_id' => $event->getKey(), 'exception' => $exception::class]);
            }
        }

        $this->info("Re-queued {$queued} stuck webhook events.");
    }
}
