<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\HostPlans\HostPlanEligibilityEnforcer;
use Illuminate\Console\Command;

final class EnforceHostPlanEligibility extends Command
{
    protected $signature = 'host-plans:enforce-eligibility';

    protected $description = 'Move hosts down to the highest plan their lifetime withdrawals allow; give girls without a plan the default plan';

    public function handle(HostPlanEligibilityEnforcer $enforcer): int
    {
        $summary = $enforcer->run();
        $this->info(sprintf(
            'Checked %d girls: %d moved down, %d given the default plan, %d unchanged.',
            $summary['checked'], $summary['moved_down'], $summary['defaulted'], $summary['unchanged'],
        ));

        if ($summary['unresolved'] > 0) {
            $this->warn(sprintf('%d girls could not be moved: no active plan fits their withdrawals. Check the plan minimums.', $summary['unresolved']));
        }

        return self::SUCCESS;
    }
}
