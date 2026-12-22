<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Fraud\CoinMarginGuard;
use App\Services\Payments\PaymentConsistencyAuditService;
use App\Services\Payments\PaymentDiscrepancyService;
use App\Support\PaymentSecurityLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

final class AuditPaymentConsistency extends Command
{
    protected $signature = 'payments:audit-consistency';

    protected $description = 'Report coin purchase, ledger and wallet inconsistencies and keep them as reviewable findings (never changes money; ids and counts only)';

    public function handle(PaymentConsistencyAuditService $audit, PaymentDiscrepancyService $discrepancies): int
    {
        // The schedule and a manual run must never overlap: both write the same findings.
        $lock = Cache::lock('payments:audit-consistency', 1800);
        if (! $lock->get()) {
            $this->components->warn('Another payment consistency audit is already running; this run was skipped.');

            return self::SUCCESS;
        }

        try {
            return $this->audit($audit, $discrepancies);
        } finally {
            $lock->release();
        }
    }

    private function audit(PaymentConsistencyAuditService $audit, PaymentDiscrepancyService $discrepancies): int
    {
        $findings = $audit->findings();
        $result = $audit->summarize($findings);
        $audit->remember($result);
        // Bookkeeping for the admin review page only: upsert findings, mark the ones no longer found as cleared_by_audit.
        $sync = $discrepancies->sync($findings);

        foreach ($result['checks'] as $name => $check) {
            $line = sprintf('%s: %d%s', PaymentConsistencyAuditService::CHECKS[$name], $check['count'], $check['ids'] === [] ? '' : ' (ids '.implode(',', $check['ids']).($check['count'] > count($check['ids']) ? ',...' : '').')');
            $informational = in_array($name, PaymentConsistencyAuditService::INFORMATIONAL, true);
            $check['count'] > 0 ? ($informational ? $this->components->warn($line) : $this->components->error($line)) : $this->components->info($line);
            if ($check['count'] > 0 && ! $informational) {
                PaymentSecurityLog::warning('Payment consistency discrepancy found.', ['check' => $name, 'discrepancies' => $check['count']]);
            }
        }
        // Configuration risk, not a ledger discrepancy: reported as a warning and never changes the exit code (F7).
        $margin = app(CoinMarginGuard::class)->evaluate();
        if ($margin['negative']) {
            $this->components->warn(sprintf('Coin economy has no margin: host share INR %s per coin (%s%%) is at or above the cheapest active pack at INR %s per coin%s.',
                $margin['host_share_per_coin_inr'], $margin['max_host_share_percent'], $margin['cheapest_pack_per_coin_inr'], $margin['package_id'] === null ? '' : ' (package '.$margin['package_id'].')'));
        }
        $this->components->info(sprintf('Findings: %d new, %d reopened, %d cleared by this audit.', $sync['opened'], $sync['reopened'], $sync['cleared']));

        if ($result['total'] > 0) {
            $this->components->warn($result['total'].' discrepancy(ies) found; no money was changed.');

            return self::FAILURE;
        }

        $this->components->info('No discrepancies. No money was changed.');

        return self::SUCCESS;
    }
}
