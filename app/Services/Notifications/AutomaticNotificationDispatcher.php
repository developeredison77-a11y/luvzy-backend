<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Jobs\SendNotificationPush;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The single entry point for the automatic notification types (new_message, missed_call, purchase_success,
 * withdrawal_update, account_verification). Asks the policy, writes the inbox row through MemberNotificationService
 * (which keeps the block, opt-out and dedupe rules), records a delivery row and queues the push after commit.
 * A denied or failed notification never raises into the caller: the business action must not depend on it.
 *
 * `incoming_call` is not sent here: its push stays in SendCallPush and writes no inbox row, so call sites ask the
 * policy directly.
 */
final class AutomaticNotificationDispatcher
{
    /** @var array<string, string> inbox `type` per key; the app and the Notifications tabs already know these */
    private const TYPES = [
        AutomaticNotificationKeys::NEW_MESSAGE => 'chat.message',
        AutomaticNotificationKeys::MISSED_CALL => 'call.missed',
        AutomaticNotificationKeys::PURCHASE_SUCCESS => 'wallet.coins_added',
        AutomaticNotificationKeys::WITHDRAWAL_UPDATE => 'withdrawal.update',
        AutomaticNotificationKeys::ACCOUNT_VERIFICATION => 'account.verification',
        AutomaticNotificationKeys::HOST_OFFLINE_ALERT => 'host.offline_alert',
        AutomaticNotificationKeys::HOST_AUTO_OFFLINE => 'call.auto_offline',
        AutomaticNotificationKeys::HOST_ONLINE_BROADCAST => 'host.online',
        AutomaticNotificationKeys::REFERRAL_REWARD_PENDING => 'referral.reward_pending',
        AutomaticNotificationKeys::REFERRAL_REWARD_APPROVED => 'referral.reward_approved',
        AutomaticNotificationKeys::REFERRAL_REWARD_REJECTED => 'referral.reward_rejected',
    ];

    public function __construct(
        private readonly AutomaticNotificationPolicy $policy,
        private readonly MemberNotificationService $inbox,
        private readonly NotificationTemplateRenderer $renderer,
        private readonly NotificationDeliveryRecorder $recorder,
    ) {}

    /**
     * @param  array<string, scalar|null>  $vars  values for the template's `{placeholders}` (and the fallback lang keys' `:params`)
     * @param  array<string, scalar|null>  $data  small, non-sensitive ids for client deep links; `link` overrides the template's deep link
     * @param  User|int|null  $actor  member who caused the event: never notified about their own action; a block between the two stops it
     * @param  string|null  $type  inbox type; defaults to the standard one of the key
     * @param  array{title?: string, message?: string}  $fallback  lang keys used when the template text is blank
     * @param  string|null  $pushSkipReason  when set, the inbox row is written but no push is sent (the reason is recorded on the delivery row)
     * @return NotificationDelivery|null the delivery row (stored or skipped), or null when nothing could be recorded
     */
    public function send(
        string $key,
        User|int $recipient,
        array $vars = [],
        array $data = [],
        ?string $dedupeKey = null,
        User|int|null $actor = null,
        bool $coalesceWhileUnread = false,
        ?string $type = null,
        array $fallback = [],
        ?string $pushSkipReason = null,
    ): ?NotificationDelivery {
        try {
            return $this->dispatch($key, $recipient, $vars, $data, $dedupeKey, $actor, $coalesceWhileUnread, $type, $fallback, $pushSkipReason);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * @param  array<string, scalar|null>  $vars
     * @param  array<string, scalar|null>  $data
     * @param  array{title?: string, message?: string}  $fallback
     */
    private function dispatch(
        string $key,
        User|int $recipient,
        array $vars,
        array $data,
        ?string $dedupeKey,
        User|int|null $actor,
        bool $coalesceWhileUnread,
        ?string $type,
        array $fallback,
        ?string $pushSkipReason = null,
    ): ?NotificationDelivery {
        if (! isset(self::TYPES[$key])) {
            return null; // Only the automatic inbox-and-push types; campaigns and calls have their own paths.
        }
        $userId = $recipient instanceof User ? (int) $recipient->getKey() : $recipient;

        $decision = $this->policy->decide($recipient, $key);
        if (! $decision->allowed) {
            return $this->recorder->skipped($userId, NotificationDelivery::SOURCE_AUTOMATIC, $key, (string) $decision->reason);
        }

        $template = NotificationTemplate::query()->where('key', $key)->automatic()->first();
        $accountType = (string) DB::table('user_profiles')->where('user_id', $userId)->value('account_type');
        $text = $this->renderer->render($template, $accountType, $vars, $fallback, $key);

        $notification = $this->inbox->notify(
            $userId, $text['title'], $text['message'], $type ?? self::TYPES[$key],
            $this->withLinkAndImage($data, $template), $dedupeKey, $actor, $coalesceWhileUnread,
        );
        if ($notification === null) {
            $why = $this->whyNotStored($userId, $dedupeKey);
            if ($why === 'duplicate' && $key === AutomaticNotificationKeys::NEW_MESSAGE) {
                return null; // Coalesced chat burst: one delivery row per burst, never one per message.
            }

            return $this->recorder->skipped($userId, NotificationDelivery::SOURCE_AUTOMATIC, $key, $why);
        }
        UserNotification::query()->whereKey($notification->getKey())->update(['template_key' => $key]);

        $delivery = $this->recorder->stored(
            $userId, NotificationDelivery::SOURCE_AUTOMATIC, $key, (int) $notification->getKey(), $pushSkipReason ?? $this->pushSkipReason($userId),
        );
        if ($delivery->push_status === NotificationDelivery::PUSH_QUEUED) {
            $deliveryId = (int) $delivery->getKey();
            DB::afterCommit(static function () use ($deliveryId): void {
                try {
                    SendNotificationPush::dispatch([$deliveryId], NotificationDelivery::SOURCE_AUTOMATIC);
                } catch (Throwable $exception) {
                    report($exception);
                    // Never leave the row looking in flight: nothing will ever push it.
                    try {
                        NotificationDelivery::query()->whereKey($deliveryId)->where('push_status', NotificationDelivery::PUSH_QUEUED)
                            ->update(['push_status' => NotificationDelivery::PUSH_FAILED, 'fcm_error' => 'dispatch_failed', 'failed_at' => now()]);
                    } catch (Throwable $inner) {
                        report($inner);
                    }
                }
            });
        }

        return $delivery;
    }

    /**
     * @param  array<string, scalar|null>  $data
     * @return array<string, scalar|null>
     */
    private function withLinkAndImage(array $data, ?NotificationTemplate $template): array
    {
        if (! isset($data['link']) && $template !== null && $template->deep_link !== null) {
            $link = NotificationPushPayload::safeLink($template->deep_link);
            if ($link !== null) {
                $data['link'] = $link;
            }
        }
        if (! isset($data['image_url']) && $template !== null && $template->image_path !== null && $template->image_path !== '') {
            $data['image_url'] = Storage::disk('public')->url($template->image_path);
        }

        return $data;
    }

    /** MemberNotificationService returned no row: a repeat of the same event, or a block between the two members. */
    private function whyNotStored(int $userId, ?string $dedupeKey): string
    {
        if (! MemberNotificationService::wantsNotifications($userId)) {
            return PolicyDecision::USER_OPTED_OUT;
        }
        if ($dedupeKey !== null && UserNotification::query()->where('user_id', $userId)->where('dedupe_key', $dedupeKey)->exists()) {
            return 'duplicate';
        }

        return 'blocked';
    }

    private function pushSkipReason(int $userId): ?string
    {
        if (! (bool) config('services.fcm.enabled')) {
            return 'fcm_disabled';
        }

        return DB::table('push_devices')->where('user_id', $userId)->exists() ? null : 'no_device';
    }
}
