<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Calls\CallService;
use Illuminate\Console\Command;

final class SweepCalls extends Command
{
    protected $signature = 'calls:sweep';

    protected $description = 'Expire unanswered calls, end calls that lost connection and bill due call minutes';

    public function handle(CallService $calls): int
    {
        $totals = $calls->sweep();
        $this->info("Checked {$totals['checked']} open calls: {$totals['missed']} missed, {$totals['ended']} ended.");

        return self::SUCCESS;
    }
}
