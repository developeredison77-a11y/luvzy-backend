<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\CoinPurchase;
use App\Services\Payments\RazorpayClient;
use App\Services\Payments\RazorpayReconciliationService;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Daily safety net for what only webhooks would tell us: refunds issued outside the admin UI (Razorpay Dashboard) and
 * chargebacks. Both are applied through the webhook's own settlement services, so this is idempotent with them.
 */
final class SweepRazorpayRefundsAndDisputes extends Command
{
    protected $signature = 'payments:sweep-razorpay-refunds-disputes {--limit=100 : Maximum credited purchases whose refunds are checked per run} {--budget=240 : Seconds after which no further purchase is started}';

    protected $description = 'Apply Razorpay refunds and disputes that no webhook delivered (current mode only)';

    public function handle(RazorpayClient $razorpay, RazorpayReconciliationService $reconciliation): int
    {
        $lock = Cache::lock('payments:sweep-razorpay-refunds-disputes', 1800);
        if (! $lock->get()) {
            $this->info('The refund and dispute sweep is already running.');

            return self::SUCCESS;
        }

        try {
            if (! $razorpay->isConfigured()) {
                $this->warn('Razorpay is not configured; nothing was swept.');

                return self::SUCCESS;
            }

            $limit = max(1, (int) $this->option('limit'));
            $deadline = now()->addSeconds(max(1, (int) $this->option('budget')));
            $this->sweepRefunds($razorpay, $reconciliation, $limit, $deadline);
            $this->sweepDisputes($reconciliation, $deadline);

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }

    private function sweepRefunds(RazorpayClient $razorpay, RazorpayReconciliationService $reconciliation, int $limit, CarbonInterface $deadline): void
    {
        // Least recently swept first (never swept = first), so every purchase of the window is visited over a few runs.
        $purchases = CoinPurchase::query()
            ->where('provider', 'razorpay')
            ->where(fn (Builder $mode) => $mode->where('mode', $razorpay->mode())->orWhereNull('mode'))
            ->whereNotNull('provider_payment_id')
            ->whereIn('status', [CoinPurchase::PAID, CoinPurchase::PARTIALLY_REFUNDED])
            ->where('paid_at', '>=', now()->subDays(RazorpayReconciliationService::sweepDays()))
            ->orderByRaw('reconciled_at IS NULL DESC')
            ->orderBy('reconciled_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $counts = [];
        $handled = 0;
        foreach ($purchases as $purchase) {
            if (now()->gte($deadline)) {
                $this->warn('Time budget reached; '.($purchases->count() - $handled).' purchases left for the next run.');
                break;
            }
            $handled++;
            foreach ($reconciliation->sweepRefunds($purchase) as $outcome => $count) {
                $counts[$outcome] = ($counts[$outcome] ?? 0) + $count;
            }
        }

        $this->info('Checked refunds of '.$handled.' purchases: '.($counts === [] ? 'nothing to apply' : json_encode($counts)));
    }

    private function sweepDisputes(RazorpayReconciliationService $reconciliation, CarbonInterface $deadline): void
    {
        try {
            $counts = $reconciliation->sweepDisputes($deadline);
        } catch (Throwable $exception) {
            // Class only: gateway messages and payloads stay out of the logs.
            logger()->warning('Razorpay dispute sweep failed.', ['exception' => $exception::class]);
            $this->warn('The dispute sweep could not read Razorpay; it retries on the next run.');

            return;
        }

        $this->info('Swept disputes: '.($counts === [] ? 'none found' : json_encode($counts)));
    }
}
