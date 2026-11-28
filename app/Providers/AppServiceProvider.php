<?php

namespace App\Providers;

use App\Models\AdminUser;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {

    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::before(static function ($user, string $ability): ?bool {
            return $user instanceof AdminUser ? $user->hasPermission($ability) : null;
        });

        RateLimiter::for('admin-login', static function ($request): array {
            $email = mb_strtolower((string) $request->input('email'));

            return [
                Limit::perMinute(5)->by($email.'|'.$request->ip()),
                Limit::perMinute(30)->by((string) $request->ip()),
            ];
        });

        RateLimiter::for('customer-auth', static fn ($request): array => [
            Limit::perMinute(8)->by(mb_strtolower((string) $request->input('email'))),
            Limit::perMinute(30)->by((string) $request->ip()),
        ]);

        RateLimiter::for('customer-otp-request', static function ($request): array {
            $limits = [
                Limit::perMinutes(10, 3)->by('phone:'.hash('sha256', (string) $request->input('phone')).'|'.$request->ip()),
                Limit::perMinutes(10, 10)->by('ip:'.$request->ip()),
            ];

            $email = mb_strtolower((string) $request->input('email'));
            if ($email !== '') {
                $limits[] = Limit::perMinutes(10, 5)->by('email:'.hash('sha256', $email).'|'.$request->ip());
            }

            return $limits;
        });

        RateLimiter::for('customer-otp-verify', static fn ($request): array => [
            Limit::perMinutes(10, 10)->by('phone:'.hash('sha256', (string) $request->input('phone')).'|'.$request->ip()),
            Limit::perMinutes(10, 30)->by('ip:'.$request->ip()),
        ]);

        RateLimiter::for('api', static fn ($request) => Limit::perMinute(120)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
        // Photo and story-media requests are image loads (one per card), so they get their own budget instead of using up 'api'.
        RateLimiter::for('member-media', static fn ($request) => Limit::perMinute(600)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
        foreach (['story-feed' => 60, 'story-upload' => 5, 'story-view' => 60, 'story-reaction' => 30, 'story-comment' => 15, 'story-report' => 5] as $name => $perMinute) {
            RateLimiter::for($name, static fn ($request) => Limit::perMinute($perMinute)
                ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
        }

        ResetPassword::createUrlUsing(static fn ($user, string $token): string => route('admin.password.reset', [
            'token' => $token,
            'email' => $user->getEmailForPasswordReset(),
        ]));
    }
}
