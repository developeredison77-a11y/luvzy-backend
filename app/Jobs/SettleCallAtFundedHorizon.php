<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Calls\CallService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Runs at the moment a paid minute of a call runs out, and one lookahead earlier (agora.billing_lookahead), and settles it
 * on the server: the next minute is charged (prepaid inside the lookahead window), or, when the caller cannot pay a minute
 * that has started, the call ends right there (and its Agora channel is banned), without waiting for a client heartbeat
 * or the once-a-minute sweeper. Harmless when the call already ended or a heartbeat settled it first.
 */
final class SettleCallAtFundedHorizon implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public readonly int $callId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [1, 3];
    }

    public function handle(CallService $calls): void
    {
        $calls->settleNow($this->callId);
    }
}
