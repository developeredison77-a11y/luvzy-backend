<?php

declare(strict_types=1);

namespace App\Services\Payments\GooglePlay;

use App\Models\CoinPurchase;
use App\Models\User;

/** The identifiers that tie a Google Play purchase back to a LUVZY member, order row and coin package. */
final class GooglePlayIdentity
{
    private const PROFILE_PREFIX = 'lvz_cp_';

    /**
     * Opaque, stable per-member id sent to Google as obfuscatedAccountId (never the raw user id). HMAC-SHA256 keyed with
     * config('app.key') used as-is (including any `base64:` prefix): it only has to be secret and constant, not decoded.
     */
    public static function accountId(User $user): string
    {
        return hash_hmac('sha256', 'luvzy-play-account:'.$user->getKey(), (string) config('app.key'));
    }

    /** obfuscatedProfileId for one order: the local coin purchase id. */
    public static function profileId(CoinPurchase $purchase): string
    {
        return self::PROFILE_PREFIX.$purchase->getKey();
    }

    /** The coin purchase id inside an obfuscatedProfileId, or null when it is not exactly `lvz_cp_<digits>`. */
    public static function purchaseIdFromProfile(?string $profileId): ?int
    {
        if ($profileId === null || preg_match('/\Alvz_cp_(\d{1,19})\z/', $profileId, $match) !== 1) {
            return null;
        }
        $digits = ltrim($match[1], '0');
        $id = (int) $digits;

        // 0 is no valid id, and 19 digits can overflow int64 (a saturated cast fails the exact round trip).
        return $digits !== '' && (string) $id === $digits ? $id : null;
    }

    /** Play in-app product id for a coin package code: `welcome-pack` becomes `coins_welcome_pack`. */
    public static function productIdFor(string $packageCode): string
    {
        return 'coins_'.str_replace('-', '_', $packageCode);
    }
}
