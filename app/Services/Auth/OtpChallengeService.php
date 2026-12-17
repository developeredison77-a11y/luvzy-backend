<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use App\Models\WebsiteLoginOtpChallenge;
use App\Services\Sms\SmsSendLogRecorder;
use App\Support\Auth\ClientIp;
use App\Support\Auth\PhoneNumber;
use App\Support\DevHost;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class OtpChallengeService
{
    private const DEMO_OTP_CODE = '123456';

    public function __construct(private readonly SmsOtpSender $sms, private readonly SmsSendLogRecorder $smsLog) {}

    /** The fixed demo code: local/testing only, and never while APITxT is on (real random codes are then sent by SMS). */
    public function demoOtpEnabled(): bool
    {
        return (bool) config('auth.demo_otp_enabled')
            && ! (bool) config('services.apitxt.enabled')
            && app()->environment(['local', 'testing'])
            && $this->appUrlIsDevHost();
    }

    /** A server mistakenly run with APP_ENV=local on a public domain must not accept the demo code. */
    private function appUrlIsDevHost(): bool
    {
        return DevHost::appUrlIsDevHost();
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
        $email = mb_strtolower($email);

        // Per-account lockout on the password guess, whatever IPs the guesses come from (same counter as the legacy login).
        // The key is the email hash whether or not the account exists, so the lock reveals nothing.
        $lockKey = 'legacy-login-failed:'.hash('sha256', $email);
        $maxFailures = max(1, (int) config('auth.legacy_login_failed_limit', 10));
        if (RateLimiter::increment($lockKey, 86400) > $maxFailures) {
            throw new ThrottleRequestsException(__('errors.auth.login_locked'), null, ['Retry-After' => RateLimiter::availableIn($lockKey)]);
        }

        $user = User::query()->where('email', $email)->where('status', 'active')->first();

        if (! $user || ! Hash::check($password, $user->password)) {
            return (string) Str::uuid();
        }
        RateLimiter::clear($lockKey);

        // Linking is for accounts that have no verified phone yet. An account that already has one cannot be re-pointed to
        // another number by whoever knows the password. The answer is the same as for a wrong password, so it is no oracle.
        if ($this->hasVerifiedPhone($user)) {
            return (string) Str::uuid();
        }

        $phoneInUse = User::query()->where('phone_number', $phone)->whereKeyNot($user->getKey())->exists();
        if ($phoneInUse) {
            return (string) Str::uuid();
        }

        return $this->createAndSendChallenge($phone, $client.'_link', (int) $user->getKey());
    }

    private function hasVerifiedPhone(User $user): bool
    {
        return $user->phone_number !== null && $user->phone_verified_at !== null;
    }

    /**
     * Send caps, counted when a challenge is actually issued (after validation and account checks), so bogus requests
     * cannot use up a victim's budget. Every counter is incremented first and compared afterwards, which is atomic, so
     * concurrent requests cannot slip past a limit between a check and a count.
     *
     * A stranger can request codes for any number, so no per-phone counter may be a hard lock for the owner:
     *  - hard caps are per (phone, requester) and per requester across all numbers, the requester being the IP (IPv6 /64);
     *  - the per-phone hourly cap is a generous brake; the per-phone daily ceiling is a cost brake that does not apply to
     *    the phone of any existing member account (deactivated included: strangers must not be able to fill it and lock the owner out), see `config/auth.php`.
     */
    private function assertWithinSendLimits(string $phone): void
    {
        $fingerprint = PhoneNumber::fingerprint($phone);
        $this->assertNotLockedOut($phone);

        $requester = $this->requester();
        $this->consume('otp-send-day:'.$fingerprint.'|'.$requester, (int) config('auth.otp_requester_daily_limit', 20), 86400, __('errors.auth.otp_daily_limit'));
        // One requester cannot spread its daily budget over many numbers.
        $this->consume('otp-requester-day:'.$requester, (int) config('auth.otp_requester_all_numbers_daily_limit', 20), 86400, __('errors.auth.otp_daily_limit'));
        $this->consume('otp-phone-hour:'.$fingerprint, (int) config('auth.otp_phone_hourly_limit', 10), 3600);
        if (! $this->belongsToMember($phone)) {
            $this->consume('otp-phone-day:'.$fingerprint, (int) config('auth.otp_phone_daily_ceiling', 50), 86400, __('errors.auth.otp_daily_limit'));
        }
        $this->consumeGlobal($phone);
    }

    /** Any existing account, suspended or closed included: a deactivated member must still be able to sign in to reach support. */
    private function belongsToMember(string $phone): bool
    {
        return User::query()->where('phone_number', $phone)->exists();
    }

    /** Increments first, then compares (atomic); 0 or less disables the limit. */
    private function consume(string $key, int $max, int $decaySeconds, ?string $message = null): void
    {
        if ($max <= 0) {
            return;
        }
        if (RateLimiter::increment($key, $decaySeconds) > $max) {
            throw new ThrottleRequestsException($message ?? 'Too Many Attempts.', null, ['Retry-After' => RateLimiter::availableIn($key)]);
        }
    }

    /**
     * App-wide hourly SMS cap (cost control). Numbers that already belong to an active account are exempt: they are
     * bounded per phone and per requester above, and the cap must never be a way to block existing members from signing in.
     * Warns at 80% and when hit, so someone can look before real users are affected.
     */
    private function consumeGlobal(string $phone): void
    {
        $max = $this->globalHourlyLimit();
        if ($max <= 0 || $this->belongsToMember($phone)) {
            return;
        }

        $count = RateLimiter::increment('otp-global-hour', 3600);
        if ($count > $max) {
            if (Cache::add('otp-global-hit-logged', 1, 3600)) {
                Log::warning('OTP global hourly SMS cap reached; new-number sign-ups are refused until it resets.', ['limit' => $max]);
            }
            throw new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => RateLimiter::availableIn('otp-global-hour')]);
        }
        if ($count >= (int) ceil($max * 0.8) && Cache::add('otp-global-80-logged', 1, 3600)) {
            Log::warning('OTP global hourly SMS cap is at 80%.', ['count' => $count, 'limit' => $max]);
        }
    }

    /** App-wide hourly cap; 0 disables it. */
    private function globalHourlyLimit(): int
    {
        return max(0, (int) config('auth.otp_global_hourly_limit', 20000));
    }

    // ---- verification guards -------------------------------------------------------------------------------------
    // Guessing a code is bounded per (phone, requester) with a hard lock, and per phone with a soft brake only: anyone can
    // start a challenge for a stranger's number, so a hard per-phone lock would let a stranger lock the owner out.
    // Worst case with the defaults: a phone sees at most 10 free wrong guesses a day; after that every wrong guess also
    // voids its challenge, and new challenges for a number without an active account are capped at 50 a day (an active
    // member's number is exempt from that daily ceiling but not from the hourly cap of 10). That is about 10 + 50 = 60
    // guesses against 900,000 codes per day (under 0.01% a day) for such a number; for a member's number the hourly cap
    // of 10 codes (about 240 a day at most) bounds it. That hourly cap is shared by every requester, so strangers who use
    // it up can delay the owner's next code by up to an hour (accepted trade-off: it caps SMS cost per number).

    /** Who is asking. The IP only: a device id header would be chosen by the caller, so it could not bound anything. */
    private function requester(): string
    {
        return hash('sha256', ClientIp::key(request()));
    }

    private function attemptsKey(string $phone): string
    {
        return 'otp-attempts:'.PhoneNumber::fingerprint($phone).'|'.$this->requester();
    }

    private function phoneFailureKey(string $phone): string
    {
        return 'otp-phone-failed:'.PhoneNumber::fingerprint($phone);
    }

    private function phoneBraked(string $phone): bool
    {
        $threshold = (int) config('auth.otp_phone_brake_threshold', 10);

        return $threshold > 0 && RateLimiter::attempts($this->phoneFailureKey($phone)) >= $threshold;
    }

    /** This requester has used up its verification attempts for this phone: no more codes or checks until the window passes. */
    private function assertNotLockedOut(string $phone): void
    {
        $key = $this->attemptsKey($phone);
        $max = (int) config('auth.otp_phone_failed_limit', 10);
        if ($max > 0 && RateLimiter::attempts($key) >= $max) {
            throw new ThrottleRequestsException(__('errors.auth.otp_locked'), null, ['Retry-After' => RateLimiter::availableIn($key)]);
        }
    }

    /** Runs before a code is evaluated: soft brake interval for a phone under attack, then the requester's attempt budget. */
    private function beginVerification(string $phone): void
    {
        if ($this->phoneBraked($phone) && ! app(OtpHumanCheck::class)->passes()) {
            $gapKey = 'otp-gap:'.PhoneNumber::fingerprint($phone);
            $interval = max(1, (int) config('auth.otp_phone_brake_interval', 60));
            if (RateLimiter::increment($gapKey, $interval) > 1) {
                throw new ThrottleRequestsException(__('errors.auth.otp_brake'), null, ['Retry-After' => RateLimiter::availableIn($gapKey)]);
            }
        }

        $key = $this->attemptsKey($phone);
        $max = (int) config('auth.otp_phone_failed_limit', 10);
        if ($max > 0 && RateLimiter::increment($key, 86400) > $max) {
            throw new ThrottleRequestsException(__('errors.auth.otp_locked'), null, ['Retry-After' => RateLimiter::availableIn($key)]);
        }
    }

    /** Wrong code. Under the brake the challenge is voided, so a failure burst cannot keep guessing on one challenge. */
    private function recordWrongCode(WebsiteLoginOtpChallenge $challenge, string $phone): void
    {
        // Decided on the atomic increment result, so parallel wrong guesses cannot all read "not braked".
        $threshold = (int) config('auth.otp_phone_brake_threshold', 10);
        $count = RateLimiter::increment($this->phoneFailureKey($phone), 86400);
        $braked = $threshold > 0 && $count > $threshold;
        if ($braked) {
            $challenge->forceFill(['attempts' => 5])->save();

            return;
        }
        $challenge->increment('attempts');
    }

    /** The owner got in: the phone's failure counters and the owner's own attempt budget start over. */
    private function recordCorrectCode(string $phone): void
    {
        RateLimiter::clear($this->phoneFailureKey($phone));
        RateLimiter::clear($this->attemptsKey($phone));
        RateLimiter::clear('otp-gap:'.PhoneNumber::fingerprint($phone));
    }

    private function createAndSendChallenge(string $phone, string $purpose, ?int $userId): string
    {
        $this->assertWithinSendLimits($phone);
        $challengeId = (string) Str::uuid();
        $demoOtpEnabled = $this->demoOtpEnabled();
        $code = $demoOtpEnabled ? self::DEMO_OTP_CODE : (string) random_int(100000, 999999);
        DB::transaction(function () use ($challengeId, $phone, $purpose, $userId, $code): void {
            // Older pending codes are cancelled, but never one requested moments ago: anyone can request a code for a
            // stranger's number, and that must not void the owner's code that is still on its way.
            WebsiteLoginOtpChallenge::query()
                ->where('phone_hash', PhoneNumber::fingerprint($phone))
                ->whereNull('consumed_at')
                ->where('created_at', '<=', now()->subSeconds(max(0, (int) config('auth.otp_keep_pending_seconds', 120))))
                ->update(['consumed_at' => now()]);

            WebsiteLoginOtpChallenge::query()->create([
                'id' => $challengeId,
                'user_id' => $userId,
                'purpose' => $purpose,
                'phone_hash' => PhoneNumber::fingerprint($phone),
                'code_hash' => $this->codeHash($challengeId, $code),
                'expires_at' => now()->addMinutes(5),
            ]);
        });

        if (! $demoOtpEnabled) {
            try {
                $receipt = $this->sms->send($phone, $code);
                $this->smsLog->recordSent($receipt, $phone, $purpose);
            } catch (SmsOtpDeliveryFailed $exception) {
                $this->smsLog->recordFailed($exception->receipt, $phone, $purpose);
                // By id through the query builder: the model has no UUID key type, so $challenge->delete() would cast the key to an integer.
                WebsiteLoginOtpChallenge::query()->whereKey($challengeId)->delete();
                throw $exception;
            }
        }

        return $challengeId;
    }

    public function verifyLoginOtp(string $phone, string $challengeId, string $code, string $client): OtpLoginVerification
    {
        $this->beginVerification($phone);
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
                $this->recordWrongCode($challenge, $phone);

                return null;
            }
            $this->recordCorrectCode($phone);

            $user = User::query()->where('phone_number', $phone)->lockForUpdate()->first();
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
        $this->beginVerification($phone);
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
                $this->recordWrongCode($challenge, $phone);

                return null;
            }
            $this->recordCorrectCode($phone);

            $user = str_ends_with($purpose, '_link')
                ? User::query()->whereKey($challenge->user_id)->where('status', 'active')->lockForUpdate()->first()
                : User::query()->where('phone_number', $phone)->where('status', 'active')->lockForUpdate()->first();

            if (! $user || (str_ends_with($purpose, '_link') && (User::query()->where('phone_number', $phone)->whereKeyNot($user->getKey())->exists() || $this->hasVerifiedPhone($user)))) {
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
