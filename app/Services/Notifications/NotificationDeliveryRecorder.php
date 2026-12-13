<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\NotificationDelivery;

/** Writes `notification_deliveries` rows. The push job later moves `queued` to `accepted`, `failed` or `skipped`. */
final class NotificationDeliveryRecorder
{
    /** Nothing was stored or pushed: the policy, the member's settings or a block said no. */
    public function skipped(
        int $userId,
        string $source,
        ?string $templateKey,
        string $reason,
        ?int $campaignId = null,
        ?int $campaignRunId = null,
        ?int $callSessionId = null,
    ): NotificationDelivery {
        return NotificationDelivery::query()->create([
            'user_id' => $userId,
            'template_key' => $templateKey,
            'campaign_id' => $campaignId,
            'campaign_run_id' => $campaignRunId,
            'call_session_id' => $callSessionId,
            'source' => $source,
            'in_app_status' => NotificationDelivery::IN_APP_SKIPPED,
            'push_status' => NotificationDelivery::PUSH_SKIPPED,
            'skip_reason' => $reason,
        ]);
    }

    /**
     * The inbox row was written. With `$pushSkipReason` the push is recorded as skipped; without it the push is `queued`
     * and the caller dispatches SendNotificationPush for the returned row.
     */
    public function stored(
        int $userId,
        string $source,
        ?string $templateKey,
        ?int $userNotificationId,
        ?string $pushSkipReason = null,
        ?int $campaignId = null,
        ?int $campaignRunId = null,
    ): NotificationDelivery {
        return NotificationDelivery::query()->create([
            'user_id' => $userId,
            'user_notification_id' => $userNotificationId,
            'template_key' => $templateKey,
            'campaign_id' => $campaignId,
            'campaign_run_id' => $campaignRunId,
            'source' => $source,
            'in_app_status' => NotificationDelivery::IN_APP_STORED,
            'push_status' => $pushSkipReason === null ? NotificationDelivery::PUSH_QUEUED : NotificationDelivery::PUSH_SKIPPED,
            'skip_reason' => $pushSkipReason,
            'queued_at' => $pushSkipReason === null ? now() : null,
        ]);
    }

    /** A push with no inbox row (an incoming call): `in_app_status` is `none`, so it is never counted as stored. The push is `queued`. */
    public function pushOnly(int $userId, string $source, ?string $templateKey, ?int $callSessionId = null): NotificationDelivery
    {
        return NotificationDelivery::query()->create([
            'user_id' => $userId,
            'template_key' => $templateKey,
            'call_session_id' => $callSessionId,
            'source' => $source,
            'in_app_status' => NotificationDelivery::IN_APP_NONE,
            'push_status' => NotificationDelivery::PUSH_QUEUED,
            'queued_at' => now(),
        ]);
    }
}
