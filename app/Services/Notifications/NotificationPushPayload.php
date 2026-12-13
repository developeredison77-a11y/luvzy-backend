<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\NotificationDelivery;
use App\Models\UserNotification;
use Illuminate\Support\Str;

/**
 * FCM message body for a notification push. Data-only, so the native service always builds the notification.
 * All data values are strings, as FCM requires.
 *
 * Privacy: an automatic push shows fixed generic text per type, never the stored inbox text. A push never carries
 * a message body, phone number, email, amount, order or payment id, or verification reason. Campaign text is the
 * admin's own broadcast copy.
 */
final class NotificationPushPayload
{
    /** Deep links the app may open; anything else is dropped. Keep in sync with the app's allowlist. */
    public const LINK_PATTERN = '#^/(home|calls|wallet|earnings|notifications|settings|host-plans|spotlight|chats(/\d+)?|profile/\d+)$#D';

    public const KIND = 'notif';

    public const CHANNEL_MESSAGES = 'luvzy_messages';

    public const CHANNEL_MISSED_CALLS = 'luvzy_calls_missed';

    public const CHANNEL_ACCOUNT = 'luvzy_account';

    public const CHANNEL_OFFERS = 'luvzy_offers';

    /** Default life of an automatic push. */
    public const AUTOMATIC_TTL_SECONDS = 86400;

    /** @var array<string, array{0: string, 1: string, 2: string}> key => title, body, android channel */
    private const AUTOMATIC = [
        AutomaticNotificationKeys::NEW_MESSAGE => ['New message', 'You have a new message', self::CHANNEL_MESSAGES],
        AutomaticNotificationKeys::MISSED_CALL => ['Missed call', 'You missed a call', self::CHANNEL_MISSED_CALLS],
        AutomaticNotificationKeys::PURCHASE_SUCCESS => ['Purchase successful', 'Your wallet was updated', self::CHANNEL_ACCOUNT],
        AutomaticNotificationKeys::WITHDRAWAL_UPDATE => ['Withdrawal update', 'Your withdrawal status has changed', self::CHANNEL_ACCOUNT],
        AutomaticNotificationKeys::ACCOUNT_VERIFICATION => ['Verification update', 'Your verification status has changed', self::CHANNEL_ACCOUNT],
    ];

    /**
     * The FCM `message` content (without the target) for one delivery, or null when nothing may be pushed.
     * `incoming_call` never goes through here: calls keep their own push (SendCallPush).
     *
     * @return array{data: array<string,string>, android: array<string,mixed>}|null
     */
    public function forDelivery(NotificationDelivery $delivery, ?UserNotification $notification, bool $transactional, ?int $ttlSeconds = null): ?array
    {
        $data = is_array($notification?->data) ? $notification->data : [];
        $link = is_string($data['link'] ?? null) ? $data['link'] : null;
        $image = is_string($data['image_url'] ?? null) ? $data['image_url'] : null;

        if ($delivery->source === NotificationDelivery::SOURCE_AUTOMATIC) {
            $generic = self::AUTOMATIC[(string) $delivery->template_key] ?? null;
            if ($generic === null) {
                return null;
            }

            return $this->build($delivery, $notification, $generic[0], $generic[1], $generic[2], true, $link, null, $ttlSeconds ?? self::AUTOMATIC_TTL_SECONDS);
        }

        if ($notification === null) {
            return null;
        }

        return $this->build(
            $delivery, $notification, (string) $notification->title, (string) $notification->message,
            $transactional ? self::CHANNEL_ACCOUNT : self::CHANNEL_OFFERS, $transactional, $link, $image,
            $ttlSeconds ?? self::AUTOMATIC_TTL_SECONDS,
        );
    }

    /** The link when it is on the allowlist, else null. */
    public static function safeLink(?string $link): ?string
    {
        return $link !== null && preg_match(self::LINK_PATTERN, $link) === 1 ? $link : null;
    }

    /** The image URL when it is https, else null. */
    public static function safeImage(?string $url): ?string
    {
        return $url !== null && strlen($url) <= 500 && preg_match('#^https://[^\s]+$#iD', $url) === 1 ? $url : null;
    }

    /** @return array{data: array<string,string>, android: array<string,mixed>} */
    private function build(
        NotificationDelivery $delivery,
        ?UserNotification $notification,
        string $title,
        string $body,
        string $channel,
        bool $transactional,
        ?string $link,
        ?string $image,
        int $ttlSeconds,
    ): array {
        return [
            'data' => [
                'kind' => self::KIND,
                'nid' => (string) ($notification?->getKey() ?? ''),
                'did' => (string) $delivery->getKey(),
                't' => Str::limit(trim(strip_tags($title)), 80, ''),
                'b' => Str::limit(trim(strip_tags($body)), 180, ''),
                'img' => self::safeImage($image) ?? '',
                'link' => self::safeLink($link) ?? '',
                'ch' => $channel,
            ],
            'android' => [
                'priority' => $transactional ? 'HIGH' : 'NORMAL',
                'ttl' => max(60, $ttlSeconds).'s',
            ],
        ];
    }
}
