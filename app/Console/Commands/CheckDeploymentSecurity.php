<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Admin\AdminMfaService;
use App\Services\Auth\OtpChallengeService;
use App\Services\Payments\RazorpayClient;
use Illuminate\Console\Command;

/**
 * Read-only deployment preflight for the settings that quietly weaken payment and rate-limit security (SEC-03).
 * Exits non-zero on any problem. Never prints a secret: only setting names and, for proxies, the (public) list entries.
 */
final class CheckDeploymentSecurity extends Command
{
    protected $signature = 'security:check-deployment {--assume-production : Judge the settings as production even when APP_ENV is not production (staging preflight)}';

    protected $description = 'Check production-critical settings (debug, trusted proxies, cookies, HTTPS, Razorpay, queue) without changing anything';

    /** @var list<string> */
    private array $problems = [];

    public function handle(RazorpayClient $razorpay): int
    {
        $production = app()->environment('production') || (bool) $this->option('assume-production');

        $this->line('APP_ENV='.app()->environment().($production ? ' (checked as production)' : ' (production-only checks are informational)'));
        $this->line('APP_DEBUG='.(config('app.debug') ? 'true' : 'false'));

        if (config('app.debug')) {
            $this->report($production, 'APP_DEBUG must be false in production');
        }

        $this->checkTrustedProxies($production);
        $this->checkAdminMfa($production);
        $this->checkDemoOtp();
        $this->checkPlayReviewerLogin($production);
        $this->checkWebOrigins($production);
        $this->checkRuntimeSettings($production);
        $this->checkGooglePlayBilling();

        if (! (bool) config('legal.member_terms.enforce', true)) {
            $this->report($production, 'LEGAL_MEMBER_TERMS_ENFORCE must be true in production (members could post and call without accepting the current Terms and Community Guidelines)');
        }
        if (! (bool) config('auth.registration_requires_date_of_birth', true)) {
            $this->report($production, 'REGISTRATION_REQUIRES_DOB must be true in production (sign-up would skip the 18+ date-of-birth check)');
        }
        if (config('session.secure') !== true) {
            $this->report($production, 'SESSION_SECURE_COOKIE must be true in production');
        }
        if (! str_starts_with(strtolower(trim((string) config('app.url'))), 'https://')) {
            $this->report($production, 'APP_URL must use https in production');
        }
        if (config('queue.default') === 'sync') {
            $this->report($production, 'QUEUE_CONNECTION must not be sync in production (payment and notification jobs would run inside the request)');
        }

        if (! (bool) config('referrals.signal_key_explicit', false)) {
            $this->report($production, 'REFERRAL_SIGNAL_KEY must be set in production (risk-signal hashes would otherwise depend on APP_KEY)');
        }

        if ((bool) config('services.razorpay.enabled', false)) {
            foreach ($razorpay->configurationIssues() as $issue) {
                $this->problems[] = $issue;
                $this->components->error($issue);
            }
            if (! str_starts_with(strtolower(trim((string) config('services.razorpay.base_url', 'https://api.razorpay.com/v1'))), 'https://')) {
                $this->report($production, 'RAZORPAY_BASE_URL must use https');
            }
        } else {
            $this->line('Razorpay is disabled: payment configuration not checked.');
        }

        if ($this->problems === []) {
            $this->components->info('No deployment problems found.');

            return self::SUCCESS;
        }

        $this->components->error(count($this->problems).' deployment problem(s) found. Nothing was changed.');

        return self::FAILURE;
    }

    /** The fixed demo code 123456 is for local/testing only (the service already ignores it elsewhere, but the flag must not be left on). */
    private function checkDemoOtp(): void
    {
        if ((bool) config('auth.demo_otp_enabled') && ! app()->environment(['local', 'testing'])) {
            $this->problems[] = 'LUVZY_DEMO_OTP must be false outside local and testing';
            $this->components->error('LUVZY_DEMO_OTP must be false outside local and testing');
        }
    }

    /** The Google Play reviewer login is an authentication exception: flag it whenever on, and fail unsafe setups. Never prints values. */
    private function checkPlayReviewerLogin(bool $production): void
    {
        $config = (array) config('auth.play_reviewer', []);
        if (! (bool) ($config['enabled'] ?? false)) {
            $this->line('Play reviewer login is disabled.');

            return;
        }

        $this->components->warn('PLAY_REVIEWER_LOGIN_ENABLED is on: a Google Play reviewer account can sign in with a fixed code. Turn it off when the review is done.');

        $unsafe = [];
        $phones = array_filter(array_map('trim', explode(',', (string) ($config['phones'] ?? ''))), static fn (string $p): bool => $p !== '');
        if ($phones === []) {
            $unsafe[] = 'PLAY_REVIEWER_PHONES is empty';
        }
        $info = password_get_info((string) ($config['code_hash'] ?? ''));
        if (($info['algo'] ?? null) === null) {
            $unsafe[] = 'PLAY_REVIEWER_CODE_HASH is not a password hash (bcrypt/argon)';
        }
        $expiresAt = trim((string) ($config['expires_at'] ?? ''));
        if ($expiresAt === '') {
            $unsafe[] = 'PLAY_REVIEWER_LOGIN_EXPIRES_AT is missing';
        } else {
            $expiry = OtpChallengeService::parsePlayReviewerExpiry($expiresAt);
            if ($expiry === null) {
                $unsafe[] = 'PLAY_REVIEWER_LOGIN_EXPIRES_AT is not an absolute ISO-8601 date-time with an offset (for example 2027-01-15T18:00:00+05:30)';
            } elseif ($expiry->isPast()) {
                $this->components->warn('PLAY_REVIEWER_LOGIN_EXPIRES_AT is in the past: the reviewer login is inactive. Turn the flag off.');
            } elseif ($expiry->greaterThan(now()->addDays(OtpChallengeService::PLAY_REVIEWER_MAX_DAYS))) {
                $unsafe[] = 'PLAY_REVIEWER_LOGIN_EXPIRES_AT is more than '.OtpChallengeService::PLAY_REVIEWER_MAX_DAYS.' days ahead';
            }
        }

        foreach ($unsafe as $message) {
            $this->problems[] = $message;
            $this->components->error($message);
        }
    }

    /** Browser-facing allowlists: CORS origins must be https; stateful and websocket origins must be set to real hosts. Names only, no origin values. */
    private function checkWebOrigins(bool $production): void
    {
        foreach ((array) config('cors.allowed_origins', []) as $origin) {
            if (! str_starts_with(strtolower(trim((string) $origin)), 'https://')) {
                $this->report($production, 'LUVZY_WEB_ORIGINS contains a non-https origin (CORS allows credentialed requests from it)');
                break;
            }
        }

        $appHost = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
        $stateful = array_filter(array_map(static fn ($d): string => strtolower(trim((string) $d)), (array) config('sanctum.stateful', [])), static fn (string $d): bool => $d !== '' && ! self::isLocalHost($d) && ($appHost === '' || preg_replace('/:\d+$/', '', $d) !== strtolower($appHost)));
        if ($production && $stateful === []) {
            $this->components->warn('SANCTUM_STATEFUL_DOMAINS has no website host (unset falls back to localhost defaults); set it to the real website hosts');
        }

        $reverb = array_map(static fn ($o): string => strtolower(trim((string) $o)), (array) config('reverb.apps.apps.0.allowed_origins', []));
        $reverb = array_values(array_filter($reverb, static fn (string $o): bool => $o !== ''));
        if ($production && ($reverb === [] || in_array('*', $reverb, true) || array_filter($reverb, static fn (string $o): bool => ! self::isLocalHost($o)) === [])) {
            $this->components->warn('REVERB_ALLOWED_ORIGINS is unset, a wildcard, or localhost only; set it to the real website hosts');
        }
    }

    private static function isLocalHost(string $host): bool
    {
        return (bool) preg_match('/^(localhost|127\.0\.0\.1|\[?::1\]?)(:\d+)?$/', $host);
    }

    /** Settings that quietly weaken a production box: legacy auth, unverified paid-call gate, debug logs, throwaway cache. */
    private function checkRuntimeSettings(bool $production): void
    {
        if ((bool) config('auth.legacy_email_auth_enabled', false)) {
            $this->report($production, 'LEGACY_EMAIL_AUTH_ENABLED must be false in production (legacy email/password endpoints are an extra sign-in path)');
        }

        if ($production && ! (bool) config('agora.paid_enforcement_verified', false)) {
            $this->components->warn('AGORA_PAID_ENFORCEMENT_VERIFIED is false: paid calls stay disabled. Expected until provider-side cut-off is verified.');
        }

        if ($production && $this->debugLogging()) {
            $this->components->warn('LOG_LEVEL resolves to debug: set LOG_LEVEL=warning or higher in production');
        }

        if (in_array((string) config('cache.default'), ['array', 'null'], true)) {
            $this->report($production, 'CACHE_STORE must not be array or null in production (rate limits and locks would not persist)');
        }
    }

    private function debugLogging(): bool
    {
        $channels = [(string) config('logging.default')];
        $default = (array) config('logging.channels.'.$channels[0], []);
        if (($default['driver'] ?? null) === 'stack') {
            $channels = array_map('strval', (array) ($default['channels'] ?? []));
        }
        foreach ($channels as $name) {
            if ((string) config('logging.channels.'.$name.'.level', 'debug') === 'debug') {
                return true;
            }
        }

        return false;
    }

    /** Google Play billing needs a package name and a readable service-account file that is not web-served. Never reads or prints the file or its path. */
    private function checkGooglePlayBilling(): void
    {
        if (! (bool) config('services.google_play.billing_enabled', false)) {
            $this->line('Google Play billing is disabled.');

            return;
        }

        $unsafe = [];
        // Test purchases are accepted only on local, testing and staging; the flag is irrelevant in production. Live purchases are
        // accepted only in production and testing. An unknown or misspelled APP_ENV is a deployment mistake (every other
        // environment-dependent safeguard would misjudge it too).
        if (! app()->environment(['local', 'testing', 'staging', 'production'])) {
            $unsafe[] = 'APP_ENV must be local, testing, staging or production when Google Play billing is enabled (found an unknown value)';
        }
        if (app()->environment('testing')) {
            $unsafe[] = 'APP_ENV must not be testing on a server when Google Play billing is enabled (testing accepts live purchases for the automated tests only)';
        }
        if (trim((string) config('services.google_play.package_name', '')) === '') {
            $unsafe[] = 'GOOGLE_PLAY_PACKAGE_NAME must be set when Google Play billing is enabled';
        }

        $baseUrl = trim((string) config('services.google_play.base_url', ''));
        if ($baseUrl !== '' && ! str_starts_with(strtolower($baseUrl), 'https://')) {
            $unsafe[] = 'GOOGLE_PLAY_API_BASE_URL must start with https:// when Google Play billing is enabled';
        }

        $path = trim((string) config('services.google_play.service_account_json', ''));
        if ($path === '') {
            $unsafe[] = 'GOOGLE_PLAY_SERVICE_ACCOUNT_JSON must be set when Google Play billing is enabled';
        } elseif (! is_file($path) || ! is_readable($path)) {
            $unsafe[] = 'The Google Play service account file is missing or not readable';
        } else {
            $resolved = $this->normalizePath((string) (realpath($path) ?: $path));
            foreach ([base_path('public'), storage_path('app/public')] as $webRoot) {
                $root = $this->normalizePath((string) (realpath($webRoot) ?: $webRoot));
                if ($resolved === $root || str_starts_with($resolved, $root.'/')) {
                    $unsafe[] = 'The Google Play service account file must not be inside a web-served directory (public or storage/app/public)';
                    break;
                }
            }
        }

        if ($unsafe === []) {
            $this->components->info('Google Play billing configuration looks safe.');

            return;
        }

        foreach ($unsafe as $message) {
            $this->problems[] = $message;
            $this->components->error($message);
        }
    }

    private function normalizePath(string $path): string
    {
        return strtolower(rtrim(str_replace('\\', '/', $path), '/'));
    }

    /** MFA can only be switched off in local and testing; a deployment judged as production must not run that way. */
    private function checkAdminMfa(bool $production): void
    {
        $flagOn = (bool) config('admin.mfa.enforced', true);
        $mfaEnforced = AdminMfaService::enforced();

        if (! $mfaEnforced) {
            $this->report($production, 'Admin MFA is not enforced (ADMIN_MFA_ENFORCED=false with APP_ENV='.app()->environment().'); it must be on for every deployment');
        } elseif (! $flagOn) {
            $this->components->warn('ADMIN_MFA_ENFORCED=false is ignored: MFA is enforced because APP_ENV is not local or testing. Remove the setting.');
        }
    }

    private function checkTrustedProxies(bool $production): void
    {
        $entries = array_values(array_filter(array_map('trim', array_map('strval', (array) config('app.trusted_proxies', []))), static fn (string $entry): bool => $entry !== ''));

        foreach ($entries as $entry) {
            if (in_array($entry, ['*', '**', 'REMOTE_ADDR'], true) || preg_match('#/0+$#', $entry)) {
                $this->report($production, 'TRUSTED_PROXIES contains a wildcard or /0 entry ('.$entry.'); the app ignores it. List exact proxy IPs or CIDRs');
            } elseif (! self::validProxy($entry)) {
                $this->problems[] = 'TRUSTED_PROXIES contains an invalid IP or CIDR ('.$entry.')';
                $this->components->error('TRUSTED_PROXIES contains an invalid IP or CIDR ('.$entry.')');
            }
        }

        if ((bool) config('app.trusted_proxies_allow_all', false)) {
            $this->components->warn('TRUSTED_PROXIES_ALLOW_ALL is on: any directly connected peer may set X-Forwarded-For. Only acceptable when the app is reachable solely through the platform edge.');
        }
        if ($entries === [] && ! (bool) config('app.trusted_proxies_allow_all', false)) {
            $this->line('TRUSTED_PROXIES is empty: no proxy is trusted (correct only when the app is not behind a proxy or load balancer).');
        }
    }

    private static function validProxy(string $entry): bool
    {
        [$ip, $prefix] = array_pad(explode('/', $entry, 2), 2, null);
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        if ($prefix === null) {
            return true;
        }
        $max = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? 128 : 32;

        return ctype_digit($prefix) && (int) $prefix <= $max;
    }

    /** A problem in production; informational elsewhere. */
    private function report(bool $production, string $message): void
    {
        if ($production) {
            $this->problems[] = $message;
            $this->components->error($message);

            return;
        }
        $this->components->warn($message.' (not production: informational)');
    }
}
