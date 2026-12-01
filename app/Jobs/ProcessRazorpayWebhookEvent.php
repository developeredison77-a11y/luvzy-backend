<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\PaymentWebhookEvent;
use App\Services\Payments\RazorpayWebhookProcessor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Applies one stored Razorpay webhook event. The webhook request only stores and queues it, so Razorpay always gets
 * its 2xx within seconds; failures retry here with backoff and reconciliation re-queues anything that got stuck.
 */
final class ProcessRazorpayWebhookEvent implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    private const BACKOFF = [60, 120, 300, 600, 1800, 3600];

    public int $tries = 12;

    public int $timeout = 60;

    /**
     * One queued job per event: re-dispatches while it is pending or backing off are dropped. The lock must outlive the
     * whole retry span: 12 tries wait the BACKOFF steps (the last one repeats) = 60+120+300+600+1800+3600*6 = 24,480 s,
     * plus run time, so 8 hours. A shorter lock would let a second job start while the first still retries.
     */
    public int $uniqueFor = 28800;

    public function __construct(public readonly int $eventId) {}

    public function uniqueId(): string
    {
        return (string) $this->eventId;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return self::BACKOFF;
    }

    public function handle(RazorpayWebhookProcessor $processor): void
    {
        if ($processor->apply($this->eventId) === RazorpayWebhookProcessor::DEFERRED) {
            // Not applicable yet (a refund before its payment was credited): try again later without raising an error.
            $this->release(self::BACKOFF[min(max(0, $this->attempts() - 1), count(self::BACKOFF) - 1)]);
        }
    }

    public function failed(?Throwable $exception = null): void
    {
        PaymentWebhookEvent::query()->whereKey($this->eventId)->whereNull('processed_at')->update(['failed_at' => now()]);
    }
}
