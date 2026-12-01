<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/** Which client is calling: the website (Sanctum session) or the Flutter app (bearer token). */
final class ClientPlatform
{
    public const WEBSITE = 'website';

    public const ANDROID = 'android';

    public const IOS = 'ios';

    /** Informational only (analytics, UI, stored purchase.platform): never a security boundary, the header is client-declared. Token vs session decides the channel; for payment eligibility every token request is the one "mobile app" channel (see RazorpayClient::unavailableReason). A session request is the website. A token request reports `ios` only when `X-Client-Platform: ios`, else `android`. */
    public static function fromRequest(Request $request): string
    {
        if (! $request->user()?->currentAccessToken() instanceof PersonalAccessToken) {
            return self::WEBSITE;
        }

        return strtolower(trim((string) $request->header('X-Client-Platform'))) === self::IOS ? self::IOS : self::ANDROID;
    }
}
