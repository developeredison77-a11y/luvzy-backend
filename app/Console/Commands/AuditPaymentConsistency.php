<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Payments\PaymentConsistencyAuditService;
use App\Support\PaymentSecurityLog;
use Illuminate\Console\Command;

final class AuditPaymentConsistency extends Command
{
    protected $signature = 'payments:audit-consistency';

    protected $description = 'Report coin purchase, ledger and wallet inconsistencies (read-only, ids and counts only)';

    public function handle(PaymentConsistencyAuditService $audit): int
    {
        $result = $audit->run();
        $audit->remember($result);

        foreach ($result['checks'] as $name => $check) {
            $line = sprintf('%s: %d%s', PaymentConsistencyAuditService::CHECKS[$name], $check['count'], $check['ids'] === [] ? '' : ' (ids '.implode(',', $check['ids']).($check['count'] > count($check['ids']) ? ',...' : '').')');
            $informational = in_array($name, PaymentConsistencyAuditService::INFORMATIONAL, true);
            $check['count'] > 0 ? ($informational ? $this->components->warn($line) : $this->components->error($line)) : $this->components->info($line);
            if ($check['count'] > 0 && ! $informational) {
                PaymentSecurityLog::warning('Payment consistency discrepancy found.', ['check' => $name, 'discrepancies' => $check['count']]);
            }
        }

        if ($result['total'] > 0) {
            $this->components->warn($result['total'].' discrepancy(ies) found; no data was changed.');

            return self::FAILURE;
        }

        $this->components->info('No discrepancies. No data was changed.');

        return self::SUCCESS;
    }
}
