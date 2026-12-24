<?php

declare(strict_types=1);

namespace App\Services\Notifications;

/** The twelve notification types that real backend events may fire. Every other template is campaign-only. */
final class AutomaticNotificationKeys
{
    public const NEW_MESSAGE = 'new_message';

    public const INCOMING_CALL = 'incoming_call';

    public const MISSED_CALL = 'missed_call';

    public const PURCHASE_SUCCESS = 'purchase_success';

    public const WITHDRAWAL_UPDATE = 'withdrawal_update';

    public const ACCOUNT_VERIFICATION = 'account_verification';

    /** To the host herself: she is offline (admin button, or the system turned her offline). */
    public const HOST_OFFLINE_ALERT = 'host_offline_alert';

    /** To the host herself: the system set her offline after consecutive unanswered calls (carries the reason). */
    public const HOST_AUTO_OFFLINE = 'host_auto_offline';

    /** To the boys: a named host is online (admin button). */
    public const HOST_ONLINE_BROADCAST = 'host_online_broadcast';

    /** To the referrer: a friend reached the goal and the reward waits for admin approval. */
    public const REFERRAL_REWARD_PENDING = 'referral_reward_pending';

    /** To the referrer: an admin approved the reward and the coins were credited. */
    public const REFERRAL_REWARD_APPROVED = 'referral_reward_approved';

    /** To the referrer: an admin did not approve the reward. */
    public const REFERRAL_REWARD_REJECTED = 'referral_reward_rejected';

    /** @return list<string> */
    public static function all(): array
    {
        return [
            self::NEW_MESSAGE,
            self::INCOMING_CALL,
            self::MISSED_CALL,
            self::PURCHASE_SUCCESS,
            self::WITHDRAWAL_UPDATE,
            self::ACCOUNT_VERIFICATION,
            self::HOST_OFFLINE_ALERT,
            self::HOST_AUTO_OFFLINE,
            self::HOST_ONLINE_BROADCAST,
            self::REFERRAL_REWARD_PENDING,
            self::REFERRAL_REWARD_APPROVED,
            self::REFERRAL_REWARD_REJECTED,
        ];
    }

    /**
     * Essential types are operational alerts, not marketing: the policy always allows them and the admin cannot switch them.
     *
     * @return list<string>
     */
    public const ESSENTIAL = [self::INCOMING_CALL];

    public static function isEssential(string $key): bool
    {
        return in_array($key, self::ESSENTIAL, true);
    }

    public static function isAutomatic(string $key): bool
    {
        return in_array($key, self::all(), true);
    }
}
