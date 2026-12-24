<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\MemberPresenceChanged;
use App\Services\Notifications\HostPresenceAlerts;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * "You are offline" push to a host an admin turned offline. Never when she turned herself offline.
 * Queued, so the presence change never waits for it. HostPresenceAlerts applies her own switch, the notification policy
 * and the shared 10-minute dedupe, and re-checks that she is still offline when the job runs.
 *
 * A missed-calls change is not handled here: MissedCallPresenceGuard sends its own single notification, which names the reason
 * (template `host_auto_offline`), so the host gets one entry. A `session_ended` change deletes her devices together with her tokens, so nothing could be delivered: skipped here.
 */
final class SendHostOfflineAlert implements ShouldQueue
{
    public string $queue = 'default';

    /** @var list<string> */
    private const SOURCES = [MemberPresenceChanged::SOURCE_ADMIN];

    public function __construct(private readonly HostPresenceAlerts $alerts) {}

    public function shouldQueue(MemberPresenceChanged $event): bool
    {
        return $event->to === 'offline' && in_array($event->source, self::SOURCES, true);
    }

    public function handle(MemberPresenceChanged $event): void
    {
        if ($event->to !== 'offline' || ! in_array($event->source, self::SOURCES, true)) {
            return;
        }
        $this->alerts->sendOfflineAlert($event->userId);
    }
}
