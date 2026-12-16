<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Presence\SessionEndPresence;
use Illuminate\Console\Command;

/** Sets online girls offline when no live token or web session of hers is left (expired or pruned credentials). */
final class SweepEndedMemberSessions extends Command
{
    protected $signature = 'presence:sweep-ended-sessions';

    protected $description = 'Set online girls offline when their last token or session has expired';

    public function handle(SessionEndPresence $presence): int
    {
        $this->info('Set '.$presence->sweepWithoutSession().' girls offline (no live session).');

        return self::SUCCESS;
    }
}
