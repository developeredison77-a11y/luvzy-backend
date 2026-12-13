<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row per recipient per notification. `push_status` is never "delivered": `accepted` means FCM answered 2xx.
 * `opened_at` and `clicked_at` come only from client reports.
 */
final class NotificationDelivery extends Model
{
    public const SOURCE_AUTOMATIC = 'automatic';

    public const SOURCE_CAMPAIGN = 'campaign';

    public const IN_APP_STORED = 'stored';

    public const IN_APP_SKIPPED = 'skipped';

    /** Push-only row (an incoming call): no inbox row exists, so it is never counted as stored. */
    public const IN_APP_NONE = 'none';

    public const PUSH_QUEUED = 'queued';

    /** Transient: a push job claimed the row and is sending it. */
    public const PUSH_SENDING = 'sending';

    public const PUSH_ACCEPTED = 'accepted';

    public const PUSH_FAILED = 'failed';

    public const PUSH_SKIPPED = 'skipped';

    protected $fillable = [
        'user_id', 'user_notification_id', 'template_key', 'campaign_id', 'campaign_run_id', 'source',
        'in_app_status', 'push_status', 'skip_reason', 'devices_targeted', 'devices_accepted', 'devices_failed',
        'call_session_id', 'fcm_error', 'queued_at', 'accepted_at', 'failed_at', 'opened_at', 'clicked_at',
    ];

    protected function casts(): array
    {
        return [
            'devices_targeted' => 'integer',
            'devices_accepted' => 'integer',
            'devices_failed' => 'integer',
            'queued_at' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime',
            'failed_at' => 'immutable_datetime',
            'opened_at' => 'immutable_datetime',
            'clicked_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function notification(): BelongsTo
    {
        return $this->belongsTo(UserNotification::class, 'user_notification_id');
    }
}
