<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminUser;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * TOTP enrolment, verification and recovery codes for administrators, plus the session markers that record a passed check.
 */
final class AdminMfaService
{
    public const SESSION_VERIFIED_AT = 'admin_mfa_verified_at';

    /** Confirmation timestamp of the MFA enrolment the session was verified against; a reset changes it and kills the session. */
    public const SESSION_EPOCH = 'admin_mfa_epoch';

    /**
     * Enrolment state (confirmation timestamp, 0 when not enrolled) seen when the session signed in. A reset changes it, so a
     * password-only session opened before the reset is ended too instead of being allowed to enrol a new device.
     */
    public const SESSION_LOGIN_EPOCH = 'admin_mfa_login_epoch';

    public const SESSION_PENDING_CODES = 'admin_mfa_pending_codes';

    /** Encrypted TOTP secret of an enrolment in progress. It lives only in the enrolling session until the first valid code. */
    public const SESSION_PENDING_SECRET = 'admin_mfa_pending_secret';

    public function __construct(private readonly Google2FA $google2fa, private readonly AdminAuditService $audit) {}

    /** MFA can be switched off (ADMIN_MFA_ENFORCED=false) only when APP_ENV is local or testing; every other environment enforces it. */
    public static function enforced(): bool
    {
        return ! app()->environment(['local', 'testing']) || (bool) config('admin.mfa.enforced', true);
    }

    public static function recentMinutes(): int
    {
        return max(1, (int) config('admin.mfa.recent_minutes', 10));
    }

    public static function epochOf(AdminUser $admin): int
    {
        return (int) $admin->two_factor_confirmed_at?->getTimestamp();
    }

    public function sessionVerified(Request $request, AdminUser $admin): bool
    {
        if (! $request->hasSession()) {
            return false;
        }
        $session = $request->session();

        return is_int($session->get(self::SESSION_VERIFIED_AT))
            && $admin->hasConfirmedTwoFactor()
            && $session->get(self::SESSION_EPOCH) === self::epochOf($admin);
    }

    public function sessionIsRecent(Request $request, AdminUser $admin, int $minutes): bool
    {
        if (! $this->sessionVerified($request, $admin)) {
            return false;
        }

        return now()->getTimestamp() - (int) $request->session()->get(self::SESSION_VERIFIED_AT) <= $minutes * 60;
    }

    public function markVerified(Request $request, AdminUser $admin): void
    {
        $request->session()->regenerate();
        $request->session()->put(self::SESSION_VERIFIED_AT, now()->getTimestamp());
        $request->session()->put(self::SESSION_EPOCH, self::epochOf($admin));
        $request->session()->put(self::SESSION_LOGIN_EPOCH, self::epochOf($admin));
    }

    /** The pending secret of the enrolment in this session, or null when this session has not started one. */
    public function peekPendingSecret(Session $session, AdminUser $admin): ?string
    {
        $payload = $session->get(self::SESSION_PENDING_SECRET);
        if (! is_string($payload)) {
            return null;
        }
        try {
            $data = json_decode(Crypt::decryptString($payload), true, 4, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            $session->forget(self::SESSION_PENDING_SECRET);

            return null;
        }
        if (! is_array($data) || ($data['id'] ?? null) !== $admin->getKey() || ! is_string($data['secret'] ?? null) || $data['secret'] === '') {
            $session->forget(self::SESSION_PENDING_SECRET);

            return null;
        }

        return $data['secret'];
    }

    /**
     * Returns this session's pending secret, creating a fresh one when it has none. The secret is never written to the database
     * before the first valid code (see confirmEnrolment()), so another session of the same admin gets a secret of its own and a
     * secret copied from one session is worthless once the real admin has confirmed theirs. A leftover unconfirmed secret in the
     * database (written by an earlier version) is dropped.
     */
    public function pendingSecret(Session $session, AdminUser $admin): string
    {
        if ($admin->two_factor_confirmed_at === null && ($admin->two_factor_secret !== null || $admin->two_factor_last_timestep !== null)) {
            $admin->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_last_timestep' => null])->save();
        }
        $secret = $this->peekPendingSecret($session, $admin);
        if ($secret === null) {
            $secret = $this->google2fa->generateSecretKey(32);
            $session->put(self::SESSION_PENDING_SECRET, Crypt::encryptString(json_encode(['id' => $admin->getKey(), 'secret' => $secret], JSON_THROW_ON_ERROR)));
        }

        return $secret;
    }

    public function forgetPendingSecret(Session $session): void
    {
        $session->forget(self::SESSION_PENDING_SECRET);
    }

    /**
     * Checks an enrolment code against the session's pending secret. Returns the accepted time step (stored on confirmation so the
     * same code cannot be replayed as a sign-in code) or null.
     */
    public function verifyEnrolmentCode(string $secret, string $code): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (! preg_match('/^\d{6}$/', $code)) {
            return null;
        }
        $step = $this->google2fa->verifyKeyNewer($secret, $code, 0, 1);

        return is_int($step) ? $step : null;
    }

    public function qrCodeDataUri(AdminUser $admin, string $secret): string
    {
        $url = $this->google2fa->getQRCodeUrl((string) config('admin.mfa.issuer'), $admin->email, $secret);
        $svg = (new Writer(new ImageRenderer(new RendererStyle(220, 1), new SvgImageBackEnd)))->writeString($url);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /**
     * Checks a TOTP code against the admin's secret. A code is accepted at most once: the time step must be newer than
     * the last accepted one, and the step is claimed with a compare-and-set update so two concurrent requests cannot both pass.
     */
    public function verifyTotp(AdminUser $admin, string $code): bool
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if ($admin->two_factor_secret === null || ! preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        $step = $this->google2fa->verifyKeyNewer(
            (string) $admin->two_factor_secret,
            $code,
            // The library returns `true` instead of the step when the old timestamp is null, so a never-used secret passes 0.
            (int) $admin->two_factor_last_timestep,
            1,
        );
        if (! is_int($step)) {
            return false;
        }

        $claimed = AdminUser::query()->whereKey($admin->getKey())
            ->where(static fn ($query) => $query->whereNull('two_factor_last_timestep')->orWhere('two_factor_last_timestep', '<', (int) $step))
            ->update(['two_factor_last_timestep' => (int) $step]);
        if ($claimed !== 1) {
            return false;
        }
        $admin->forceFill(['two_factor_last_timestep' => (int) $step])->syncOriginal();

        return true;
    }

    /**
     * Finishes enrolment after the first valid code, and returns the plaintext recovery codes (shown once). With a `$secret` (the
     * session's pending secret) it is written to the admin only now, under a row lock; null comes back when the admin is already
     * enrolled, so two sessions confirming at once cannot both win. Without `$secret` the admin's stored secret is confirmed.
     *
     * @return list<string>|null
     */
    public function confirmEnrolment(AdminUser $admin, ?string $secret = null, ?int $step = null): ?array
    {
        $codes = $this->newRecoveryCodes();
        $done = DB::transaction(function () use ($admin, $secret, $step, $codes): bool {
            $locked = AdminUser::query()->lockForUpdate()->find($admin->getKey());
            if ($locked === null || ($secret !== null && $locked->two_factor_confirmed_at !== null)) {
                return false;
            }
            $attributes = ['two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => $this->hashAll($codes)];
            if ($secret !== null) {
                $attributes += ['two_factor_secret' => $secret, 'two_factor_last_timestep' => $step];
            }
            $locked->forceFill($attributes)->save();
            $admin->forceFill($locked->only(array_keys($attributes)))->syncOriginal();

            return true;
        });
        if (! $done) {
            return null;
        }
        // Alerting hook: a new second factor was activated on this account.
        Log::notice('Admin MFA enrolment completed.', ['admin_id' => $admin->getKey()]);

        return $codes;
    }

    /** @return list<string> plaintext codes, to be shown once */
    public function regenerateRecoveryCodes(AdminUser $admin): array
    {
        $codes = $this->newRecoveryCodes();
        $admin->forceFill(['two_factor_recovery_codes' => $this->hashAll($codes)])->save();

        return $codes;
    }

    public function recoveryCodesRemaining(AdminUser $admin): int
    {
        return count((array) $admin->two_factor_recovery_codes);
    }

    /** Consumes a recovery code (single use). The hash comparison is constant time. */
    public function consumeRecoveryCode(AdminUser $admin, string $input): bool
    {
        $candidate = $this->hashCode($input);
        if ($candidate === null) {
            return false;
        }

        return DB::transaction(function () use ($admin, $candidate): bool {
            $locked = AdminUser::query()->lockForUpdate()->find($admin->getKey());
            $stored = array_values((array) $locked?->two_factor_recovery_codes);
            $match = null;
            foreach ($stored as $index => $hash) {
                if (hash_equals((string) $hash, $candidate)) {
                    $match = $index;
                }
            }
            if ($match === null) {
                return false;
            }
            unset($stored[$match]);
            $locked->forceFill(['two_factor_recovery_codes' => array_values($stored)])->save();
            $admin->forceFill(['two_factor_recovery_codes' => array_values($stored)])->syncOriginal();

            return true;
        });
    }

    /**
     * Removes enrolment so the admin must enrol again at the next sign in, signs out remembered logins and clears every
     * attempt counter and lock of the account, so the fresh enrolment is not throttled by the old one.
     */
    public function reset(AdminUser $admin): void
    {
        $admin->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_timestep' => null,
        ])->setRememberToken(Str::random(60));
        $admin->save();
        $this->unlock($admin);
        // Alerting hook: the second factor of this account was removed.
        Log::warning('Admin MFA reset: two-factor authentication removed from an administrator account.', ['admin_id' => $admin->getKey()]);
    }

    /**
     * Lifts the lock and forgets every failed-attempt counter of an admin: lock, lock level, the per-admin and 24 hour counters,
     * and (by bumping a generation that is part of the key) the per-IP counters, whose IPs are not known here.
     */
    public function unlock(AdminUser $admin): void
    {
        Cache::forget($this->lockKey($admin));
        Cache::forget($this->levelKey($admin));
        RateLimiter::clear($this->adminKey($admin));
        RateLimiter::clear($this->dayKey($admin));
        Cache::forever($this->generationKey($admin), $this->generation($admin) + 1);
    }

    /** @param list<string> $codes */
    public function stashPendingCodes(Session $session, array $codes): void
    {
        $session->put(self::SESSION_PENDING_CODES, Crypt::encryptString(json_encode($codes, JSON_THROW_ON_ERROR)));
    }

    /** @return list<string>|null */
    public function pendingCodes(Session $session): ?array
    {
        $payload = $session->get(self::SESSION_PENDING_CODES);
        if (! is_string($payload)) {
            return null;
        }
        try {
            $codes = json_decode(Crypt::decryptString($payload), true, 4, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            $session->forget(self::SESSION_PENDING_CODES);

            return null;
        }

        return is_array($codes) ? array_values($codes) : null;
    }

    /**
     * Counts one code attempt BEFORE the code is checked, so a burst of parallel requests cannot verify more guesses than the
     * limits allow. Three limits apply: per admin and IP (5 a minute); per admin whatever the IP (10 per 15 minutes, then an
     * escalating lock: 15 minutes, doubling for each further lockout in 24 hours, up to 24 hours); and a slow-guessing cap per
     * admin in 24 hours (30), which locks the same way and logs a warning, with an earlier warning at 15. Returns false when the
     * attempt must be refused without checking the code. Call clearAttempts() after a success.
     */
    public function beginAttempt(Request $request, AdminUser $admin, string $action): bool
    {
        if (Cache::has($this->lockKey($admin))) {
            $this->audit->record($request, $action, 'throttled', $admin);

            return false;
        }

        if (RateLimiter::hit($this->attemptKey($request, $admin), 60) > (int) config('admin.mfa.max_attempts', 5)) {
            $this->audit->record($request, $action, 'throttled', $admin);

            return false;
        }

        $failures = RateLimiter::hit($this->adminKey($admin), $this->adminWindowSeconds());
        $daily = RateLimiter::hit($this->dayKey($admin), 24 * 3600);

        // A parallel request may have locked the account while this one was counting: refuse it without adding to the lockout.
        if (Cache::has($this->lockKey($admin))) {
            $this->audit->record($request, $action, 'throttled', $admin);

            return false;
        }

        if ($failures > (int) config('admin.mfa.max_attempts_per_admin', 10) || $daily > (int) config('admin.mfa.max_attempts_24h', 30)) {
            $this->lockOut($request, $admin, $action, max($failures, $daily));

            return false;
        }

        if ($daily === (int) config('admin.mfa.alert_attempts_24h', 15)) {
            Log::warning('Admin MFA: many failed codes for one administrator account in 24 hours.', [
                'admin_id' => $admin->getKey(),
                'ip' => $request->ip(),
                'attempts_24h' => $daily,
                'during' => $action,
            ]);
        }

        return true;
    }

    public function clearAttempts(Request $request, AdminUser $admin): void
    {
        RateLimiter::clear($this->attemptKey($request, $admin));
        RateLimiter::clear($this->adminKey($admin));
        RateLimiter::clear($this->dayKey($admin));
        Cache::forget($this->levelKey($admin));
    }

    private function lockOut(Request $request, AdminUser $admin, string $action, int $failures): void
    {
        // Parallel requests that cross the limit together: only the one holding this short guard records the lock, so the
        // lockout level rises one step. The per-admin counter is left to decay (it is not cleared here).
        if (! Cache::add($this->lockingKey($admin), 1, 10)) {
            return;
        }
        try {
            if (Cache::has($this->lockKey($admin))) {
                return;
            }
            $key = $this->levelKey($admin);
            Cache::add($key, 0, now()->addDay());
            $level = max(1, (int) Cache::increment($key));
            $minutes = min(24 * 60, (int) config('admin.mfa.lockout_minutes', 15) * (2 ** min($level - 1, 10)));
            Cache::put($this->lockKey($admin), now()->addMinutes($minutes)->getTimestamp(), now()->addMinutes($minutes));
        } finally {
            Cache::forget($this->lockingKey($admin));
        }

        $this->audit->record($request, 'admin.mfa.locked', 'throttled', $admin, AdminUser::class, $admin->getKey(), null, null, ['lock_minutes' => $minutes, 'lockout_level' => $level, 'attempts' => $failures, 'during' => $action]);
        // Alerting hook: ships to whatever log channel ops watches (the admin panel has no notification channel of its own).
        Log::warning('Admin MFA lockout: repeated failed codes for one administrator account.', [
            'admin_id' => $admin->getKey(),
            'ip' => $request->ip(),
            'lock_minutes' => $minutes,
            'lockout_level' => $level,
            'during' => $action,
        ]);
    }

    private function adminWindowSeconds(): int
    {
        return max(60, (int) config('admin.mfa.admin_window_minutes', 15) * 60);
    }

    /** Same-origin relative /admin path only; anything else (absolute URL, //host, backslashes, MFA pages) falls back. */
    public static function safeIntended(mixed $value, string $fallback = '/admin/dashboard'): string
    {
        if (! is_string($value) || $value === '' || strlen($value) > 2000 || preg_match('/[\x00-\x1F\x7F\\\\]/', $value)) {
            return $fallback;
        }
        if (! preg_match('#^/admin(?:/[^?\#]*)?(?:\?[^\#]*)?$#', $value) || str_starts_with($value, '//')) {
            return $fallback;
        }
        $path = (string) parse_url($value, PHP_URL_PATH);
        if (parse_url($value, PHP_URL_HOST) !== null || str_contains($path, '..') || str_starts_with($path, '/admin/mfa') || $path === '/admin/login' || $path === '/admin/logout') {
            return $fallback;
        }

        return $value;
    }

    /**
     * The page an admin asked for before MFA interrupted them (session `url.intended`), reduced to a safe same-origin /admin
     * path. Laravel's guest redirect stores an absolute URL, so a URL on this host is cut down to its path and query.
     */
    public static function pullIntended(Request $request, string $fallback = '/admin/dashboard'): string
    {
        $value = $request->session()->pull('url.intended');
        if (is_string($value) && preg_match('#^https?://#i', $value)) {
            $parts = parse_url($value);
            if (! is_array($parts) || strtolower((string) ($parts['host'] ?? '')) !== strtolower($request->getHost())) {
                return $fallback;
            }
            $value = ($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
        }

        return self::safeIntended($value, $fallback);
    }

    private function attemptKey(Request $request, AdminUser $admin): string
    {
        $generation = $this->generation($admin);

        return 'admin-mfa:'.$admin->getKey().($generation > 0 ? '#'.$generation : '').'|'.$request->ip();
    }

    private function dayKey(AdminUser $admin): string
    {
        return 'admin-mfa-day:'.$admin->getKey();
    }

    private function lockingKey(AdminUser $admin): string
    {
        return 'admin-mfa-locking:'.$admin->getKey();
    }

    /** Part of the per-IP key: unlock() raises it, which drops every per-IP counter of the admin at once. */
    private function generationKey(AdminUser $admin): string
    {
        return 'admin-mfa-gen:'.$admin->getKey();
    }

    private function generation(AdminUser $admin): int
    {
        return (int) Cache::get($this->generationKey($admin), 0);
    }

    private function adminKey(AdminUser $admin): string
    {
        return 'admin-mfa-admin:'.$admin->getKey();
    }

    private function lockKey(AdminUser $admin): string
    {
        return 'admin-mfa-lock:'.$admin->getKey();
    }

    private function levelKey(AdminUser $admin): string
    {
        return 'admin-mfa-lock-level:'.$admin->getKey();
    }

    /** @return list<string> */
    private function newRecoveryCodes(): array
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        $codes = [];
        for ($i = 0; $i < (int) config('admin.mfa.recovery_code_count', 10); $i++) {
            $code = '';
            for ($j = 0; $j < 10; $j++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $codes[] = substr($code, 0, 5).'-'.substr($code, 5);
        }

        return $codes;
    }

    /**
     * @param  list<string>  $codes
     * @return list<string>
     */
    private function hashAll(array $codes): array
    {
        return array_map(fn (string $code): string => (string) $this->hashCode($code), $codes);
    }

    /** Keyed hash (the app key is the key): a database leak alone cannot confirm a guess of a ~49 bit code. */
    private function hashCode(string $code): ?string
    {
        $normalised = strtolower(preg_replace('/[\s-]+/', '', $code) ?? '');
        if (! preg_match('/^[a-z0-9]{10}$/', $normalised)) {
            return null;
        }

        return hash_hmac('sha256', $normalised, (string) config('app.key'));
    }
}
