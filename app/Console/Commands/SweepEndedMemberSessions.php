<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Calls\RingDevicePresence;
use App\Services\Presence\SessionEndPresence;
use Illuminate\Console\Command;

/** Sets online girls offline when no live token or web session of hers is left (expired or pruned credentials), or when no phone of hers can ring. */
final class SweepEndedMemberSessions extends Command
{
    protected $signature = 'presence:sweep-ended-sessions';

    protected $description = 'Set online girls offline when their last token or session has expired';

    public function handle(SessionEndPresence $presence, RingDevicePresence $ringDevices): int
    {
        $this->info('Set '.$presence->sweepWithoutSession().' girls offline (no live session).');
        $this->info('Set '.$ringDevices->sweep().' girls offline (no phone that can ring).');

        return self::SUCCESS;
    }
}
