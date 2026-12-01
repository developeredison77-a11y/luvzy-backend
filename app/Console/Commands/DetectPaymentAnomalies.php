<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Payments\PaymentAnomalyService;
use Illuminate\Console\Command;

final class DetectPaymentAnomalies extends Command
{
    protected $signature = 'payments:detect-anomalies';

    protected $description = 'Raise alerts for unusual per-user payment activity (monitoring only, nothing is blocked)';

    public function handle(PaymentAnomalyService $anomalies): int
    {
        $new = $anomalies->detect();
        foreach ($new as $alert) {
            $this->line(sprintf('user %d: %s = %d (window %d min)', $alert['user_id'], $alert['rule'], $alert['count'], $alert['window_minutes']));
        }
        $this->info(count($new).' new payment alert(s).');

        return self::SUCCESS;
    }
}
