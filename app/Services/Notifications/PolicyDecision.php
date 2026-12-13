<?php

declare(strict_types=1);

namespace App\Services\Notifications;

/** Outcome of AutomaticNotificationPolicy::decide(). `reason` is a notification_deliveries.skip_reason when denied. */
final class PolicyDecision
{
    public const MASTER_OFF = 'master_off';

    public const TYPE_OFF = 'type_off';

    public const AUDIENCE_OFF = 'audience_off';

    public const USER_OVERRIDE = 'user_override';

    public const USER_OPTED_OUT = 'user_opted_out';

    private function __construct(
        public readonly bool $allowed,
        public readonly ?string $reason,
    ) {}

    public static function allow(): self
    {
        return new self(true, null);
    }

    public static function deny(string $reason): self
    {
        return new self(false, $reason);
    }
}
