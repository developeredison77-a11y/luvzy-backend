<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\AccountReregistrationBlock;
use App\Models\User;
use App\Models\WebsiteLoginOtpChallenge;
use App\Services\Sms\SmsSendLogRecorder;
use App\Support\Auth\ClientIp;
use App\Support\Auth\PhoneNumber;
use App\Support\DevHost;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

use function Illuminate\Support\defer;

final class OtpChallengeService
{
    private const DEMO_OTP_CODE = '123456';

    /** Column is string(16). */
    private const DELETION_PURPOSE = 'website_delete';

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

        return $this->createAndSendChallenge($phone, $client.'_login', null, $this->playReviewerUser($phone));
    }

    // ---- Google Play reviewer login (login only; off by default; see docs/ai/latest-audit/play-reviewer-access.md) ----

    /** Longest the reviewer login may stay on ahead of now; the deployment check and the runtime use the same limit. */
    public const PLAY_REVIEWER_MAX_DAYS = 30;

    /** Wrong reviewer codes (all phones together) after which the reviewer path switches itself off until the code is rotated. */
    private const PLAY_REVIEWER_MAX_WRONG_CODES = 20;

    /**
     * The expiry as an absolute instant, or null. Only an ISO-8601 date-time WITH an offset or `Z` is accepted
     * (`2027-01-15T18:00:00+05:30`): relative words ("+7 days", "tomorrow"), date-only and offset-less values are
     * rejected, because they would either never expire or depend on the server time zone.
     */
    public static function parsePlayReviewerExpiry(string $value): ?CarbonImmutable
    {
        $value = trim($value);
        if (preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(Z|[+-]\d{2}:\d{2})$/', $value, $m) !== 1) {
            return null;
        }
        try {
            $parsed = CarbonImmutable::createFromFormat(DATE_ATOM, $value);
        } catch (Throwable) {
            return null;
        }
        // "2027-02-30T..." would roll over silently: require the same wall-clock time back.
        if (! $parsed instanceof CarbonImmutable || $parsed->format('Y-m-d\TH:i:s') !== $m[1]) {
            return null;
        }

        return $parsed;
    }

    /** On only with the flag, a code hash, and an absolute expiry in the future and at most 30 days ahead. */
    private function playReviewerActive(): bool
    {
        $config = (array) config('auth.play_reviewer', []);
        $hash = trim((string) ($config['code_hash'] ?? ''));
        if (! (bool) ($config['enabled'] ?? false) || $hash === '') {
            return false;
        }
        $expiry = self::parsePlayReviewerExpiry((string) ($config['expires_at'] ?? ''));
        if ($expiry === null || ! $expiry->isFuture() || $expiry->greaterThan(now()->addDays(self::PLAY_REVIEWER_MAX_DAYS))) {
            return false;
        }

        return (int) Cache::get($this->playReviewerWrongKey($hash), 0) < self::PLAY_REVIEWER_MAX_WRONG_CODES;
    }

    /** Tied to the configured hash, so rotating the code starts a fresh count. */
    private function playReviewerWrongKey(string $hash): string
    {
        return 'play-reviewer:wrong-codes:'.hash('sha256', $hash);
    }

    /** Counts one wrong reviewer code across every phone and IP; the 20th switches the reviewer path off (one warning). */
    private function recordPlayReviewerWrongCode(string $phone): void
    {
        $key = $this->playReviewerWrongKey(trim((string) config('auth.play_reviewer.code_hash')));
        Cache::add($key, 0, now()->addDays(self::PLAY_REVIEWER_MAX_DAYS + 1));
        if ((int) Cache::increment($key) === self::PLAY_REVIEWER_MAX_WRONG_CODES) {
            Log::warning('Play reviewer login switched off: too many wrong codes. Rotate the code and re-enable it deliberately.', ['phone_last4' => $this->phoneLast4($phone)]);
        }
    }

    /** Allowlisted phones, normalised to +91XXXXXXXXXX like the login phone field. */
    private function playReviewerPhoneAllowed(string $phone): bool
    {
        foreach (explode(',', (string) config('auth.play_reviewer.phones', '')) as $entry) {
            $digits = preg_replace('/\D+/', '', $entry) ?? '';
            if (strlen($digits) === 10) {
                $digits = '91'.$digits;
            }
            if ($digits !== '' && hash_equals('+'.$digits, $phone)) {
                return true;
            }
        }

        return false;
    }

    /** The reviewer account for this phone, or null: feature inactive, phone not allowlisted, or no ACTIVE account owns it (no special path then). */
    private function playReviewerUser(string $phone): ?User
    {
        if (! $this->playReviewerActive() || ! $this->playReviewerPhoneAllowed($phone)) {
            return null;
        }

        return User::query()->where('phone_number', $phone)->where('status', 'active')->first();
    }

    private function playReviewerCodeMatches(string $code): bool
    {
        try {
            return Hash::check($code, (string) config('auth.play_reviewer.code_hash'));
        } catch (Throwable) {
            return false;
        }
    }

    private function phoneLast4(string $phone): string
    {
        return substr($phone, -4);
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

        // A blocked number is refused only at verify, after the caller has proved they hold it.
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

    private function createAndSendChallenge(string $phone, string $purpose, ?int $userId, ?User $reviewer = null): string
    {
        [$challengeId, $code] = $this->issueChallenge($phone, $purpose, $userId, $reviewer !== null);
        if ($reviewer !== null) {
            // No SMS and no real code: the challenge hash is of an unguessable placeholder; only the reviewer code can pass.
            Log::notice('Play reviewer login challenge issued.', ['user_id' => $reviewer->getKey(), 'phone_last4' => $this->phoneLast4($phone)]);

            return $challengeId;
        }
        $this->deliverChallenge($phone, $purpose, $challengeId, $code);

        return $challengeId;
    }

    /** @return array{string, string} challenge id and the plain code (never stored) */
    private function issueChallenge(string $phone, string $purpose, ?int $userId, bool $reviewer = false): array
    {
        $this->assertWithinSendLimits($phone);
        $challengeId = (string) Str::uuid();
        $code = $reviewer
            ? 'reviewer-'.Str::random(40)
            : ($this->demoOtpEnabled() ? self::DEMO_OTP_CODE : (string) random_int(100000, 999999));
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

        return [$challengeId, $code];
    }

    /** @throws SmsOtpDeliveryFailed after the challenge is deleted again */
    private function deliverChallenge(string $phone, string $purpose, string $challengeId, string $code): void
    {
        if ($this->demoOtpEnabled()) {
            return;
        }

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

    /**
     * Signed-out account deletion from the website. Answers the same for a number with an account and for one without:
     * send limits are counted either way, the SMS goes out after the response (so timing says nothing), and a number with
     * no account gets a challenge that is never delivered and can never verify. A delivery failure is swallowed for the same reason.
     *
     * @throws SmsOtpNotConfigured
     */
    public function requestDeletionOtp(string $phone): string
    {
        if (! $this->demoOtpEnabled()) {
            $this->sms->assertConfigured();
        }

        $user = User::query()->where('phone_number', $phone)->first();

        // A number with no account gets a real challenge row too (user_id null, never delivered), so the send limits, the
        // older-challenge cancelling and the wrong-code brake behave exactly as for a member. Known trade-off, same as the
        // login OTP: the per-phone daily ceiling and the global hourly cap skip member numbers (so strangers cannot lock a
        // member out), so a patient caller sending 51+ requests for one number could tell whether it has an account.
        [$challengeId, $code] = $this->issueChallenge($phone, self::DELETION_PURPOSE, $user ? (int) $user->getKey() : null);
        if (! $user) {
            return $challengeId;
        }

        defer(function () use ($phone, $challengeId, $code): void {
            try {
                $this->deliverChallenge($phone, self::DELETION_PURPOSE, $challengeId, $code);
            } catch (Throwable $exception) {
                Log::warning('Account deletion SMS was not delivered.', ['reason' => class_basename($exception)]);
            }
        });

        return $challengeId;
    }

    /**
     * Proves control of the account phone for a deletion. Any account status is accepted (a suspended member can still
     * close her account), but only a challenge issued for deletion. The challenge is consumed here; see reopenDeletionChallenge.
     *
     * @throws ValidationException
     */
    public function verifyDeletionOtp(string $phone, string $challengeId, string $code): User
    {
        $this->beginVerification($phone);
        $user = DB::transaction(function () use ($phone, $challengeId, $code): ?User {
            $challenge = WebsiteLoginOtpChallenge::query()
                ->whereKey($challengeId)
                ->where('phone_hash', PhoneNumber::fingerprint($phone))
                ->where('purpose', self::DELETION_PURPOSE)
                ->lockForUpdate()
                ->first();

            if (! $challenge || $challenge->consumed_at || $challenge->expires_at->isPast() || $challenge->attempts >= 5) {
                return null;
            }

            // A challenge without a user (number with no account) is a decoy: every guess counts as wrong, the same as for a member.
            $codeMatches = hash_equals($challenge->code_hash, $this->codeHash($challengeId, $code));
            if ($challenge->user_id === null || ! $codeMatches) {
                $this->recordWrongCode($challenge, $phone);

                return null;
            }
            $this->recordCorrectCode($phone);

            $user = User::query()->whereKey($challenge->user_id)->where('phone_number', $phone)->lockForUpdate()->first();
            if (! $user) {
                $challenge->increment('attempts');

                return null;
            }

            $challenge->forceFill(['consumed_at' => now()])->save();

            return $user;
        });

        if (! $user) {
            throw ValidationException::withMessages(['otp' => __('errors.auth.otp_invalid')]);
        }

        return $user;
    }

    /** The code was right but the account could not be closed yet (call, withdrawal): she may retry with the same code until it expires. */
    public function reopenDeletionChallenge(string $challengeId): void
    {
        WebsiteLoginOtpChallenge::query()->whereKey($challengeId)->where('purpose', self::DELETION_PURPOSE)->update(['consumed_at' => null]);
    }

    public function verifyLoginOtp(string $phone, string $challengeId, string $code, string $client): OtpLoginVerification
    {
        $this->beginVerification($phone);
        $blocked = false;
        $verification = DB::transaction(function () use ($phone, $challengeId, $code, $client, &$blocked): ?OtpLoginVerification {
            $challenge = WebsiteLoginOtpChallenge::query()
                ->whereKey($challengeId)
                ->where('phone_hash', PhoneNumber::fingerprint($phone))
                ->where('purpose', $client.'_login')
                ->lockForUpdate()
                ->first();

            if (! $challenge || $challenge->consumed_at || $challenge->expires_at->isPast() || $challenge->attempts >= 5) {
                return null;
            }

            $reviewer = $this->playReviewerUser($phone);
            $matches = hash_equals($challenge->code_hash, $this->codeHash($challengeId, $code));
            $reviewerMatch = false;
            if (! $matches && $reviewer !== null) {
                $reviewerMatch = $this->playReviewerCodeMatches($code);
                if (! $reviewerMatch) {
                    Log::warning('Play reviewer login: wrong code.', ['user_id' => $reviewer->getKey(), 'phone_last4' => $this->phoneLast4($phone)]);
                    $this->recordPlayReviewerWrongCode($phone);
                }
            }
            if (! $matches && ! $reviewerMatch) {
                $this->recordWrongCode($challenge, $phone);

                return null;
            }
            $this->recordCorrectCode($phone);
            if ($reviewerMatch && $reviewer !== null) {
                Log::notice('Play reviewer login: signed in.', ['user_id' => $reviewer->getKey(), 'phone_last4' => $this->phoneLast4($phone)]);
            }

            $user = User::query()->where('phone_number', $phone)->lockForUpdate()->first();
            // Told before the sign-up form. An existing account with this number signs in as usual.
            if (! $user && AccountReregistrationBlock::blocksPhone($phone)) {
                $challenge->forceFill(['consumed_at' => now()])->save();
                $blocked = true;

                return null;
            }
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

        if ($blocked) {
            throw $this->registrationBlocked();
        }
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
        $blocked = false;
        $user = DB::transaction(function () use ($phone, $challengeId, $code, $purpose, &$blocked): ?User {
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

            // Linking must not attach a number that may not register again.
            if (str_ends_with($purpose, '_link') && AccountReregistrationBlock::blocksPhone($phone)) {
                $challenge->forceFill(['consumed_at' => now()])->save();
                $blocked = true;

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

        if ($blocked) {
            throw $this->registrationBlocked();
        }
        if (! $user) {
            throw ValidationException::withMessages(['otp' => __('errors.auth.otp_invalid')]);
        }

        return $user;
    }

    private function registrationBlocked(): HttpResponseException
    {
        return new HttpResponseException(response()->json(['message' => __('registration.blocked'), 'code' => 'registration_blocked'], 403));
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
