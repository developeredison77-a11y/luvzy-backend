<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

final class DeploymentSecurityCheckTest extends TestCase
{
    private function goodProduction(): void
    {
        config([
            'app.debug' => false,
            'app.url' => 'https://www.luvzy.example',
            'app.trusted_proxies' => ['10.0.0.0/8', '2001:db8::/32'],
            'app.trusted_proxies_allow_all' => false,
            'session.secure' => true,
            'queue.default' => 'database',
            'admin.mfa.enforced' => true,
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
            'TRUSTED_PROXIES contains a wildcard' => ['app.trusted_proxies' => ['*']],
            'wildcard or /0 entry (0.0.0.0/0)' => ['app.trusted_proxies' => ['0.0.0.0/0']],
            'invalid IP or CIDR (10.0.0.0/40)' => ['app.trusted_proxies' => ['10.0.0.0/40']],
            'invalid IP or CIDR (not-an-ip)' => ['app.trusted_proxies' => ['not-an-ip']],
            'SESSION_SECURE_COOKIE must be true' => ['session.secure' => false],
            'APP_URL must use https' => ['app.url' => 'http://www.luvzy.example'],
            'QUEUE_CONNECTION must not be sync' => ['queue.default' => 'sync'],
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

    public function test_disabled_razorpay_is_not_checked(): void
    {
        $this->goodProduction();
        config(['services.razorpay.enabled' => false, 'services.razorpay.key_id' => '']);

        $this->artisan('security:check-deployment', ['--assume-production' => true])->assertExitCode(0);
    }
}
