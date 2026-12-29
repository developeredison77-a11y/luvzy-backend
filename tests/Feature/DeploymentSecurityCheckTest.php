<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class DeploymentSecurityCheckTest extends TestCase
{
    private function goodProduction(): void
    {
        config([
            'app.debug' => false,
            'legal.member_terms.enforce' => true,
            'auth.registration_requires_date_of_birth' => true,
            'app.url' => 'https://www.luvzy.example',
            'app.trusted_proxies' => ['10.0.0.0/8', '2001:db8::/32'],
            'app.trusted_proxies_allow_all' => false,
            'session.secure' => true,
            'queue.default' => 'database',
            'referrals.signal_key_explicit' => true,
            'admin.mfa.enforced' => true,
            'auth.demo_otp_enabled' => false,
            'auth.legacy_email_auth_enabled' => false,
            'agora.paid_enforcement_verified' => true,
            'cors.allowed_origins' => ['https://www.luvzy.example'],
            'sanctum.stateful' => ['www.luvzy.example', 'api.luvzy.example'],
            'reverb.apps.apps.0.allowed_origins' => ['www.luvzy.example'],
            'logging.default' => 'stack',
            'logging.channels.stack.channels' => ['single'],
            'logging.channels.single.level' => 'warning',
            'cache.default' => 'file',
            'services.razorpay' => [
                'enabled' => true, 'mode' => 'test', 'key_id' => 'rzp_test_publicid', 'key_secret' => 'deployment_secret_value_xyz',
                'base_url' => 'https://api.razorpay.com/v1', 'allow_test_in_production' => true,
            ],
        ]);
    }

    public function test_good_production_settings_pass_and_no_secret_is_printed(): void
    {
        $this->goodProduction();

        $this->artisan('security:check-deployment', ['--assume-production' => true])
            ->doesntExpectOutputToContain('deployment_secret_value_xyz')
            ->expectsOutputToContain('No deployment problems found.')
            ->assertExitCode(0);
    }

    public function test_each_production_problem_fails_the_check(): void
    {
        $cases = [
            'APP_DEBUG must be false' => ['app.debug' => true],
            'LEGAL_MEMBER_TERMS_ENFORCE must be true' => ['legal.member_terms.enforce' => false],
            'REGISTRATION_REQUIRES_DOB must be true' => ['auth.registration_requires_date_of_birth' => false],
            'TRUSTED_PROXIES contains a wildcard' => ['app.trusted_proxies' => ['*']],
            'wildcard or /0 entry (0.0.0.0/0)' => ['app.trusted_proxies' => ['0.0.0.0/0']],
            'invalid IP or CIDR (10.0.0.0/40)' => ['app.trusted_proxies' => ['10.0.0.0/40']],
            'invalid IP or CIDR (not-an-ip)' => ['app.trusted_proxies' => ['not-an-ip']],
            'SESSION_SECURE_COOKIE must be true' => ['session.secure' => false],
            'APP_URL must use https' => ['app.url' => 'http://www.luvzy.example'],
            'QUEUE_CONNECTION must not be sync' => ['queue.default' => 'sync'],
            'REFERRAL_SIGNAL_KEY must be set' => ['referrals.signal_key_explicit' => false],
            'LEGACY_EMAIL_AUTH_ENABLED must be false' => ['auth.legacy_email_auth_enabled' => true],
            'LUVZY_WEB_ORIGINS contains a non-https origin' => ['cors.allowed_origins' => ['https://www.luvzy.example', 'http://app.luvzy.example']],
            'CACHE_STORE must not be array or null' => ['cache.default' => 'array'],
            'RAZORPAY_BASE_URL must use https' => ['services.razorpay.base_url' => 'http://api.razorpay.com/v1'],
            'RAZORPAY_KEY_ID does not match RAZORPAY_MODE' => ['services.razorpay.key_id' => 'rzp_live_publicid'],
        ];

        foreach ($cases as $expected => $override) {
            $this->goodProduction();
            config($override);

            $this->artisan('security:check-deployment', ['--assume-production' => true])
                ->expectsOutputToContain($expected)
                ->assertExitCode(1);
        }
    }

    public function test_a_deployment_where_admin_mfa_would_not_be_enforced_fails(): void
    {
        $this->goodProduction();
        config(['admin.mfa.enforced' => false]);

        $this->artisan('security:check-deployment', ['--assume-production' => true])
            ->expectsOutputToContain('Admin MFA is not enforced')
            ->assertExitCode(1);
    }

    public function test_the_mfa_flag_is_ignored_with_a_warning_outside_local_and_testing(): void
    {
        $this->goodProduction();
        config(['admin.mfa.enforced' => false]);
        $this->app['env'] = 'production';

        $this->artisan('security:check-deployment')
            ->expectsOutputToContain('ADMIN_MFA_ENFORCED=false is ignored')
            ->assertExitCode(0);
    }

    public function test_outside_production_the_production_only_checks_are_informational(): void
    {
        $this->goodProduction();
        config(['app.debug' => true, 'session.secure' => false, 'app.url' => 'http://localhost', 'queue.default' => 'sync']);

        $this->artisan('security:check-deployment')->assertExitCode(0);
    }

    public function test_allow_all_opt_in_is_reported_as_a_warning(): void
    {
        $this->goodProduction();
        config(['app.trusted_proxies' => [], 'app.trusted_proxies_allow_all' => true]);

        $this->artisan('security:check-deployment', ['--assume-production' => true])
            ->expectsOutputToContain('TRUSTED_PROXIES_ALLOW_ALL is on')
            ->assertExitCode(0);
    }

    public function test_soft_production_settings_only_warn(): void
    {
        $cases = [
            'AGORA_PAID_ENFORCEMENT_VERIFIED is false' => ['agora.paid_enforcement_verified' => false],
            'SANCTUM_STATEFUL_DOMAINS has no website host' => ['sanctum.stateful' => ['localhost', 'localhost:5173', 'www.luvzy.example']],
            'REVERB_ALLOWED_ORIGINS is unset' => ['reverb.apps.apps.0.allowed_origins' => []],
            'REVERB_ALLOWED_ORIGINS is unset, a wildcard' => ['reverb.apps.apps.0.allowed_origins' => ['*']],
            'LOG_LEVEL resolves to debug' => ['logging.channels.single.level' => 'debug'],
        ];

        foreach ($cases as $expected => $override) {
            $this->goodProduction();
            config($override);

            $this->artisan('security:check-deployment', ['--assume-production' => true])
                ->expectsOutputToContain($expected)
                ->assertExitCode(0);
        }
    }

    public function test_file_cache_and_empty_web_origins_pass_in_production(): void
    {
        $this->goodProduction();
        config(['cache.default' => 'file', 'cors.allowed_origins' => []]);

        $this->artisan('security:check-deployment', ['--assume-production' => true])
            ->expectsOutputToContain('No deployment problems found.')
            ->assertExitCode(0);
    }

    public function test_new_production_checks_are_informational_outside_production(): void
    {
        $this->goodProduction();
        config([
            'auth.legacy_email_auth_enabled' => true,
            'cors.allowed_origins' => ['http://localhost:5173'],
            'cache.default' => 'array',
            'logging.channels.single.level' => 'debug',
        ]);

        $this->artisan('security:check-deployment')->assertExitCode(0);
    }

    public function test_disabled_razorpay_is_not_checked(): void
    {
        $this->goodProduction();
        config(['services.razorpay.enabled' => false, 'services.razorpay.key_id' => '']);

        $this->artisan('security:check-deployment', ['--assume-production' => true])->assertExitCode(0);
    }

    public function test_demo_otp_flag_fails_outside_local_and_testing(): void
    {
        $this->goodProduction();
        config(['auth.demo_otp_enabled' => true]);
        $this->app['env'] = 'production';

        $this->artisan('security:check-deployment')
            ->expectsOutputToContain('LUVZY_DEMO_OTP must be false outside local and testing')
            ->assertExitCode(1);
    }

    public function test_play_reviewer_login_disabled_is_fine_and_enabled_is_a_warning(): void
    {
        $this->goodProduction();
        config(['auth.play_reviewer.enabled' => false]);
        $this->artisan('security:check-deployment', ['--assume-production' => true])
            ->expectsOutputToContain('Play reviewer login is disabled.')->assertExitCode(0);

        $this->reviewerConfig();
        $this->artisan('security:check-deployment', ['--assume-production' => true])
            ->expectsOutputToContain('PLAY_REVIEWER_LOGIN_ENABLED is on')
            ->doesntExpectOutputToContain('+919876500001')
            ->assertExitCode(0);
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function unsafeReviewerConfigs(): array
    {
        return [
            'no expiry' => [['expires_at' => ''], 'PLAY_REVIEWER_LOGIN_EXPIRES_AT is missing'],
            'invalid expiry' => [['expires_at' => 'soon'], 'not an absolute ISO-8601'],
            'relative expiry' => [['expires_at' => 'next week'], 'not an absolute ISO-8601'],
            'relative word expiry' => [['expires_at' => 'tomorrow'], 'not an absolute ISO-8601'],
            'date only expiry' => [['expires_at' => '2027-01-15'], 'not an absolute ISO-8601'],
            'no offset expiry' => [['expires_at' => '2027-01-15T18:00:00'], 'not an absolute ISO-8601'],
            'impossible date expiry' => [['expires_at' => '2027-02-30T18:00:00+05:30'], 'not an absolute ISO-8601'],
            'too far ahead' => [['expires_at' => '+45 days'], 'more than 30 days ahead'],
            'no phones' => [['phones' => ' , '], 'PLAY_REVIEWER_PHONES is empty'],
            'plain code instead of hash' => [['code_hash' => '482913'], 'not a password hash'],
        ];
    }

    /** @param array<string, string> $override */
    #[DataProvider('unsafeReviewerConfigs')]
    public function test_unsafe_play_reviewer_setup_fails_without_printing_values(array $override, string $expected): void
    {
        $this->goodProduction();
        $this->reviewerConfig($override);

        $this->artisan('security:check-deployment', ['--assume-production' => true])
            ->expectsOutputToContain($expected)
            ->doesntExpectOutputToContain('+919876500001')
            ->doesntExpectOutputToContain('482913')
            ->assertExitCode(1);
    }

    public function test_a_valid_absolute_expiry_with_an_offset_passes_and_the_past_only_warns(): void
    {
        $this->goodProduction();
        $this->reviewerConfig(['expires_at' => now()->addDays(10)->setTimezone('Asia/Kolkata')->format('Y-m-d\\TH:i:sP')]);
        $this->artisan('security:check-deployment', ['--assume-production' => true])->assertExitCode(0);

        $this->reviewerConfig(['expires_at' => now()->subDay()->format('Y-m-d\\TH:i:sP')]);
        $this->artisan('security:check-deployment', ['--assume-production' => true])
            ->expectsOutputToContain('is in the past')->assertExitCode(0);
    }

    public function test_google_play_billing_disabled_is_informational(): void
    {
        $this->goodProduction();
        config(['services.google_play.billing_enabled' => false]);

        $this->artisan('security:check-deployment', ['--assume-production' => true])
            ->expectsOutputToContain('Google Play billing is disabled')
            ->assertExitCode(0);
    }

    public function test_google_play_billing_enabled_with_safe_config_passes(): void
    {
        $this->goodProduction();
        $file = $this->fakeServiceAccountFile(sys_get_temp_dir());
        try {
            $this->playConfig($file);
            $this->artisan('security:check-deployment', ['--assume-production' => true])
                ->expectsOutputToContain('Google Play billing configuration looks safe')
                ->doesntExpectOutputToContain('fake-sa-content')
                ->assertExitCode(0);
        } finally {
            @unlink($file);
        }
    }

    public function test_google_play_billing_with_an_unknown_app_env_fails_and_a_known_one_passes(): void
    {
        $this->goodProduction();
        $file = $this->fakeServiceAccountFile(sys_get_temp_dir());
        try {
            $this->playConfig($file);
            $original = $this->app['env'];
            foreach (['prod', 'live', 'Production '] as $env) {
                $this->app['env'] = $env;
                $this->artisan('security:check-deployment', ['--assume-production' => true])
                    ->expectsOutputToContain('APP_ENV must be local, testing, staging or production when Google Play billing is enabled')
                    ->assertExitCode(1);
            }
            foreach (['staging', 'production'] as $env) {
                $this->app['env'] = $env;
                $this->artisan('security:check-deployment', ['--assume-production' => true])
                    ->doesntExpectOutputToContain('APP_ENV must be local, testing, staging or production')
                    ->run();
            }
            $this->app['env'] = $original;
        } finally {
            @unlink($file);
        }
    }

    public function test_google_play_billing_on_a_testing_app_env_fails_and_staging_passes(): void
    {
        $this->goodProduction();
        $file = $this->fakeServiceAccountFile(sys_get_temp_dir());
        try {
            $this->playConfig($file);
            // Passing environments first: the command instance keeps earlier problems within one test application.
            foreach (['staging', 'production'] as $env) {
                $this->app['env'] = $env;
                $this->artisan('security:check-deployment', ['--assume-production' => true])
                    ->doesntExpectOutputToContain('APP_ENV must not be testing')
                    ->assertExitCode(0);
            }
            $this->app['env'] = 'testing';
            $this->artisan('security:check-deployment', ['--assume-production' => true])
                ->expectsOutputToContain('APP_ENV must not be testing on a server when Google Play billing is enabled')
                ->assertExitCode(1);
        } finally {
            @unlink($file);
        }
    }

    public function test_google_play_billing_enabled_with_a_non_https_base_url_fails(): void
    {
        $this->goodProduction();
        $file = $this->fakeServiceAccountFile(sys_get_temp_dir());
        try {
            $this->playConfig($file, ['base_url' => 'http://androidpublisher.googleapis.com/androidpublisher/v3']);
            $this->artisan('security:check-deployment', ['--assume-production' => true])
                ->expectsOutputToContain('GOOGLE_PLAY_API_BASE_URL must start with https://')
                ->assertExitCode(1);
        } finally {
            @unlink($file);
        }
    }

    public function test_google_play_billing_enabled_without_package_name_fails(): void
    {
        $this->goodProduction();
        $file = $this->fakeServiceAccountFile(sys_get_temp_dir());
        try {
            $this->playConfig($file, ['package_name' => '']);
            $this->artisan('security:check-deployment', ['--assume-production' => true])
                ->expectsOutputToContain('GOOGLE_PLAY_PACKAGE_NAME must be set')
                ->assertExitCode(1);
        } finally {
            @unlink($file);
        }
    }

    public function test_google_play_billing_enabled_without_service_account_path_fails(): void
    {
        $this->goodProduction();
        $this->playConfig('');
        $this->artisan('security:check-deployment', ['--assume-production' => true])
            ->expectsOutputToContain('GOOGLE_PLAY_SERVICE_ACCOUNT_JSON must be set')
            ->assertExitCode(1);
    }

    public function test_google_play_billing_enabled_with_missing_file_fails_without_printing_the_path(): void
    {
        $this->goodProduction();
        $missing = sys_get_temp_dir().DIRECTORY_SEPARATOR.'luvzy-missing-sa-'.bin2hex(random_bytes(4)).'.json';
        $this->playConfig($missing);

        $this->artisan('security:check-deployment', ['--assume-production' => true])
            ->expectsOutputToContain('service account file is missing or not readable')
            ->doesntExpectOutputToContain('luvzy-missing-sa-')
            ->assertExitCode(1);
    }

    public function test_google_play_service_account_inside_a_web_directory_fails(): void
    {
        $this->goodProduction();
        $public = $this->fakeServiceAccountFile(base_path('public'));
        $storagePublicDir = storage_path('app/public');
        if (! is_dir($storagePublicDir)) {
            mkdir($storagePublicDir, 0777, true);
        }
        $storagePublic = $this->fakeServiceAccountFile($storagePublicDir);
        try {
            foreach ([$public, $storagePublic] as $file) {
                $this->playConfig($file);
                $this->artisan('security:check-deployment', ['--assume-production' => true])
                    ->expectsOutputToContain('must not be inside a web-served directory')
                    ->doesntExpectOutputToContain('fake-sa-content')
                    ->assertExitCode(1);
            }
        } finally {
            @unlink($public);
            @unlink($storagePublic);
        }
    }

    private function fakeServiceAccountFile(string $dir): string
    {
        $file = rtrim($dir, '/\\').DIRECTORY_SEPARATOR.'luvzy-fake-sa-'.bin2hex(random_bytes(4)).'.json';
        file_put_contents($file, '{"note":"fake-sa-content"}');

        return $file;
    }

    /** @param array<string, mixed> $override */
    private function playConfig(string $path, array $override = []): void
    {
        // A server with billing on never runs as `testing` (the check reports that).
        $this->app['env'] = 'production';
        config(['services.google_play' => array_merge([
            'billing_enabled' => true,
            'package_name' => 'in.luvzy.app',
            'service_account_json' => $path,
        ], $override)]);
    }

    /** @param array<string, string> $override */
    private function reviewerConfig(array $override = []): void
    {
        $merged = array_merge([
            'enabled' => true,
            'phones' => '+919876500001',
            'code_hash' => Hash::make('482913'),
            'expires_at' => now()->addDays(7)->toIso8601String(),
        ], $override);
        if (str_starts_with($merged['expires_at'], '+')) {
            $merged['expires_at'] = now()->modify($merged['expires_at'])->toIso8601String();
        }
        config(['auth.play_reviewer' => $merged]);
    }
}
