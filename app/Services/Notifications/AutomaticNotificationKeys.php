<?php

declare(strict_types=1);

namespace App\Services\Notifications;

/** The six notification types that real backend events may fire. Every other template is campaign-only. */
final class AutomaticNotificationKeys
{
    public const NEW_MESSAGE = 'new_message';

    public const INCOMING_CALL = 'incoming_call';

    public const MISSED_CALL = 'missed_call';

    public const PURCHASE_SUCCESS = 'purchase_success';

    public const WITHDRAWAL_UPDATE = 'withdrawal_update';

    public const ACCOUNT_VERIFICATION = 'account_verification';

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
        ];
    }

    public static function isAutomatic(string $key): bool
    {
        return in_array($key, self::all(), true);
    }
}
