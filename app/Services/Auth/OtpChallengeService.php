<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use App\Models\WebsiteLoginOtpChallenge;
use App\Support\Auth\PhoneNumber;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class OtpChallengeService
{
    private const DEMO_OTP_CODE = '123456';

    public function __construct(private readonly TwilioSmsOtpSender $sms) {}

    public function demoOtpEnabled(): bool
    {
        return (bool) config('auth.demo_otp_enabled')
            && app()->environment(['local', 'testing'])
            && $this->appUrlIsDevHost();
    }

    /** A server mistakenly run with APP_ENV=local on a public domain must not accept the demo code. */
    private function appUrlIsDevHost(): bool
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return false;
        }
        $host = strtolower(trim($host, '[]'));

        return in_array($host, ['localhost', '127.0.0.1', '::1'], true)
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.localhost');
    }

    public function requestLoginOtp(string $phone, string $client): string
    {
        if (! $this->demoOtpEnabled()) {
            $this->sms->assertConfigured();
        }

        return $this->createAndSendChallenge($phone, $client.'_login', null);
    }

    /** Must run inside the account-creation transaction; return a field key so failed attempts commit. */
    public function consumeVerifiedRegistrationChallenge(string $phone, string $challengeId, string $registrationToken, string $client): ?string
    {
        $challenge = WebsiteLoginOtpChallenge::query()
            ->whereKey($challengeId)
            ->where('phone_hash', PhoneNumber::fingerprint($phone))
            ->where('purpose', $client.'_login')
            ->lockForUpdate()
            ->first();

        if (! $challenge || $challenge->consumed_at || ! $challenge->verified_at || $challenge->expires_at->isPast() || $challenge->registration_attempts >= 5) {
            return 'challenge_id';
        }

        $expectedHash = hash_hmac('sha256', $registrationToken, (string) config('app.key'));
        if (! $challenge->registration_token_hash || ! hash_equals($challenge->registration_token_hash, $expectedHash)) {
            $challenge->increment('registration_attempts');

            return 'registration_token';
        }

        if (User::query()->where('phone_number', $phone)->exists()) {
            return 'phone';
        }

        $challenge->forceFill([
            'consumed_at' => now(),
            'registration_token_hash' => null,
        ])->save();

        return null;
    }

    public function requestPhoneLinkOtp(string $email, string $password, string $phone, string $client): string
    {
        if (! $this->demoOtpEnabled()) {
            $this->sms->assertConfigured();
        }
        $user = User::query()->where('email', mb_strtolower($email))->where('status', 'active')->first();

        if (! $user || ! Hash::check($password, $user->password)) {
            return (string) Str::uuid();
        }

        $phoneInUse = User::query()->where('phone_number', $phone)->whereKeyNot($user->getKey())->exists();
        if ($phoneInUse) {
            return (string) Str::uuid();
        }

        return $this->createAndSendChallenge($phone, $client.'_link', (int) $user->getKey());
    }

    /**
     * Per-phone and global hourly caps, counted only when a challenge is actually issued (after validation and
     * account checks), so bogus requests cannot use up a victim's budget.
     */
    private function assertWithinSendLimits(string $phone): void
    {
        $limits = [['otp-phone-hour:'.PhoneNumber::fingerprint($phone), (int) config('auth.otp_phone_hourly_limit', 10)]];
        if ($this->globalHourlyLimit() > 0) {
            $limits[] = ['otp-global-hour', $this->globalHourlyLimit()];
        }

        foreach ($limits as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                throw new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => RateLimiter::availableIn($key)]);
            }
        }
    }

    private function recordSend(string $phone): void
    {
        RateLimiter::hit('otp-phone-hour:'.PhoneNumber::fingerprint($phone), 3600);
        if ($this->globalHourlyLimit() > 0) {
            RateLimiter::hit('otp-global-hour', 3600);
        }
    }

    /** Opt-in app-wide hourly cap; 0 or unset means disabled. */
    private function globalHourlyLimit(): int
    {
        return max(0, (int) config('auth.otp_global_hourly_limit', 0));
    }

    private function createAndSendChallenge(string $phone, string $purpose, ?int $userId): string
    {
        $this->assertWithinSendLimits($phone);
        $challengeId = (string) Str::uuid();
        $demoOtpEnabled = $this->demoOtpEnabled();
        $code = $demoOtpEnabled ? self::DEMO_OTP_CODE : (string) random_int(100000, 999999);
        $challenge = DB::transaction(function () use ($challengeId, $phone, $purpose, $userId, $code): WebsiteLoginOtpChallenge {
            WebsiteLoginOtpChallenge::query()
                ->where('phone_hash', PhoneNumber::fingerprint($phone))
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);

            return WebsiteLoginOtpChallenge::query()->create([
                'id' => $challengeId,
                'user_id' => $userId,
                'purpose' => $purpose,
                'phone_hash' => PhoneNumber::fingerprint($phone),
                'code_hash' => $this->codeHash($challengeId, $code),
                'expires_at' => now()->addMinutes(5),
            ]);
        });

        $this->recordSend($phone);

        if (! $demoOtpEnabled) {
            try {
                $this->sms->send($phone, $code);
            } catch (SmsOtpDeliveryFailed $exception) {
                $challenge->delete();
                throw $exception;
            }
        }

        return $challengeId;
    }

    public function verifyLoginOtp(string $phone, string $challengeId, string $code, string $client): OtpLoginVerification
    {
        $verification = DB::transaction(function () use ($phone, $challengeId, $code, $client): ?OtpLoginVerification {
            $challenge = WebsiteLoginOtpChallenge::query()
                ->whereKey($challengeId)
                ->where('phone_hash', PhoneNumber::fingerprint($phone))
                ->where('purpose', $client.'_login')
                ->lockForUpdate()
                ->first();

            if (! $challenge || $challenge->consumed_at || $challenge->expires_at->isPast() || $challenge->attempts >= 5) {
                return null;
            }

            if (! hash_equals($challenge->code_hash, $this->codeHash($challengeId, $code))) {
                $challenge->increment('attempts');

                return null;
            }

            $user = User::query()->where('phone_number', $phone)->where('status', 'active')->lockForUpdate()->first();
            if (! $user) {
                $registrationToken = str_pad((string) random_int(0, 9_999_999_999), 10, '0', STR_PAD_LEFT).Str::random(16);
                $challenge->forceFill([
                    'verified_at' => now(),
                    'registration_token_hash' => hash_hmac('sha256', $registrationToken, (string) config('app.key')),
                    'registration_attempts' => 0,
                    'expires_at' => now()->addMinutes(10),
                ])->save();

                return new OtpLoginVerification(null, $registrationToken);
            }

            if (! $user->phone_verified_at) {
                $user->forceFill(['phone_verified_at' => now()])->save();
            }

            $challenge->forceFill(['consumed_at' => now()])->save();

            return new OtpLoginVerification($user);
        });

        if (! $verification) {
            throw ValidationException::withMessages(['otp' => __('errors.auth.otp_invalid')]);
        }

        return $verification;
    }

    public function verifyPhoneLinkOtp(string $phone, string $challengeId, string $code, string $client): User
    {
        return $this->verifyChallenge($phone, $challengeId, $code, $client.'_link');
    }

    private function verifyChallenge(string $phone, string $challengeId, string $code, string $purpose): User
    {
        $user = DB::transaction(function () use ($phone, $challengeId, $code, $purpose): ?User {
            $challenge = WebsiteLoginOtpChallenge::query()
                ->whereKey($challengeId)
                ->where('phone_hash', PhoneNumber::fingerprint($phone))
                ->where('purpose', $purpose)
                ->lockForUpdate()
                ->first();

            if (! $challenge || $challenge->consumed_at || $challenge->expires_at->isPast() || $challenge->attempts >= 5) {
                return null;
            }

            if (! hash_equals($challenge->code_hash, $this->codeHash($challengeId, $code))) {
                $challenge->increment('attempts');

                return null;
            }

            $user = str_ends_with($purpose, '_link')
                ? User::query()->whereKey($challenge->user_id)->where('status', 'active')->lockForUpdate()->first()
                : User::query()->where('phone_number', $phone)->where('status', 'active')->lockForUpdate()->first();

            if (! $user || (str_ends_with($purpose, '_link') && User::query()->where('phone_number', $phone)->whereKeyNot($user->getKey())->exists())) {
                $challenge->increment('attempts');

                return null;
            }

            if (str_ends_with($purpose, '_link')) {
                $user->forceFill(['phone_number' => $phone, 'phone_verified_at' => now()])->save();
            } elseif (! $user->phone_verified_at) {
                $user->forceFill(['phone_verified_at' => now()])->save();
            }

            $challenge->forceFill(['consumed_at' => now()])->save();

            return $user;
        });

        if (! $user) {
            throw ValidationException::withMessages(['otp' => __('errors.auth.otp_invalid')]);
        }

        return $user;
    }

    private function codeHash(string $challengeId, string $code): string
    {
        $key = (string) config('app.key');
        if ($key === '') {
            throw new RuntimeException('Application key is not configured.');
        }

        return hash_hmac('sha256', $challengeId.':'.$code, $key);
    }
}
