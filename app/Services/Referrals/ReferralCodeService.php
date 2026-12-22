<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Models\ReferralCode;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;

/** Each boy has one stable, random referral code (Crockford base32, never derived from his id or phone). */
final class ReferralCodeService
{
    private const ATTEMPTS = 5;

    public function codeFor(User $boy): ReferralCode
    {
        $existing = ReferralCode::query()->where('user_id', $boy->getKey())->first();
        if ($existing !== null) {
            return $existing;
        }

        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            try {
                $code = new ReferralCode(['code' => $this->generate(), 'is_active' => true]);
                $code->forceFill(['user_id' => $boy->getKey()])->save();

                return $code;
            } catch (UniqueConstraintViolationException $e) {
                // Either a concurrent request created this user's code, or the random code collided.
                $existing = ReferralCode::query()->where('user_id', $boy->getKey())->first();
                if ($existing !== null) {
                    return $existing;
                }
                if ($attempt === self::ATTEMPTS) {
                    throw $e;
                }
            }
        }

        throw new \LogicException('Unreachable: referral code generation exhausted.');
    }

    /** Canonical form of a typed or pasted code, or null when it cannot be a code. */
    public static function normalize(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $code = strtoupper(preg_replace('/[\s-]+/', '', $raw) ?? '');
        $code = strtr($code, ['O' => '0', 'I' => '1', 'L' => '1']);

        return preg_match('/\A[0-9A-HJKMNP-TV-Z]{8}\z/', $code) === 1 ? $code : null;
    }

    public function shareUrl(ReferralCode $code): string
    {
        return rtrim((string) config('referrals.share_base_url'), '/').'/register?ref='.$code->code;
    }

    private function generate(): string
    {
        $max = strlen(ReferralCode::ALPHABET) - 1;
        $out = '';
        for ($i = 0; $i < ReferralCode::LENGTH; $i++) {
            $out .= ReferralCode::ALPHABET[random_int(0, $max)];
        }

        return $out;
    }
}
