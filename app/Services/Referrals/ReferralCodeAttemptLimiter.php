<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Support\IpPrefix;
use Illuminate\Support\Facades\RateLimiter;

/** Slows down guessing of referral codes at sign-up: failed attempts per challenge and per network. */
final class ReferralCodeAttemptLimiter
{
    private const CHALLENGE_MAX = 5;

    private const CHALLENGE_DECAY = 600;

    private const NETWORK_MAX = 20;

    private const NETWORK_DECAY = 3600;

    public function exhausted(string $challengeId, ?string $ip): bool
    {
        if (RateLimiter::tooManyAttempts($this->challengeKey($challengeId), self::CHALLENGE_MAX)) {
            return true;
        }
        $network = $this->networkKey($ip);

        return $network !== null && RateLimiter::tooManyAttempts($network, self::NETWORK_MAX);
    }

    public function hit(string $challengeId, ?string $ip): void
    {
        RateLimiter::hit($this->challengeKey($challengeId), self::CHALLENGE_DECAY);
        $network = $this->networkKey($ip);
        if ($network !== null) {
            RateLimiter::hit($network, self::NETWORK_DECAY);
        }
    }

    private function challengeKey(string $challengeId): string
    {
        return 'referral-code:challenge:'.sha1($challengeId);
    }

    private function networkKey(?string $ip): ?string
    {
        $prefix = IpPrefix::of($ip);

        return $prefix === null ? null : 'referral-code:network:'.sha1($prefix);
    }
}
