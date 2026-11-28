<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\CallSession;
use App\Services\Calls\AgoraChannelBanException;
use App\Services\Calls\AgoraChannelControlService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Bans a finished call's Agora channel. Dispatched after the call's terminal transition has committed. */
final class BanCallChannel implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $timeout = 30;

    public function __construct(public readonly int $callId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 15, 30, 60];
    }

    public function handle(AgoraChannelControlService $agora): void
    {
        $call = CallSession::query()->find($this->callId);
        // Never ban a channel that is still in use, and do nothing when the REST credentials were removed meanwhile.
        if ($call === null || ! $call->isTerminal() || ! $agora->enabled()) {
            return;
        }

        try {
            $agora->banChannel($call->channel_name);
        } catch (AgoraChannelBanException $exception) {
            $context = [
                'call_id' => $call->getKey(),
                'channel' => $call->channel_name,
                'status' => $exception->status,
                'agora_message' => $exception->agoraMessage,
                'attempt' => $this->attempts(),
            ];

            if ($exception->retryable) {
                Log::warning('Agora channel ban failed; it will be retried.', $context);

                throw $exception;
            }

            // Bad credentials or a rejected request do not heal by retrying.
            Log::error('Agora channel ban was rejected and will not be retried.', $context);
            $this->fail($exception);
        }
    }

    public function failed(?Throwable $exception): void
    {
        if ($exception instanceof AgoraChannelBanException && $exception->retryable) {
            Log::error('Agora channel ban gave up after its last retry.', [
                'call_id' => $this->callId,
                'status' => $exception->status,
            ]);
        }
    }
}
