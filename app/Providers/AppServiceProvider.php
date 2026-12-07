<?php

namespace App\Providers;

use App\Models\AdminUser;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void {}

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->pinCanonicalUrlInProduction();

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
                Limit::perMinutes(10, 3)->by('phone:'.hash('sha256', (string) $request->input('phone')).'|'.self::ipKey($request)),
                Limit::perMinutes(10, 10)->by('ip:'.self::ipKey($request)),
            ];

            // The IP-independent per-phone and global hourly SMS caps are counted on actual sends in OtpChallengeService.
            $email = mb_strtolower((string) $request->input('email'));
            if ($email !== '') {
                $limits[] = Limit::perMinutes(10, 5)->by('email:'.hash('sha256', $email).'|'.self::ipKey($request));
            }

            return $limits;
        });

        // No per-phone hourly limit here: throttling runs before validation, so anyone could lock a victim out.
        // Guessing is bounded per challenge (5 attempts) instead.
        RateLimiter::for('customer-otp-verify', static fn ($request): array => [
            Limit::perMinutes(10, 10)->by('phone:'.hash('sha256', (string) $request->input('phone')).'|'.self::ipKey($request)),
            Limit::perMinutes(10, 30)->by('ip:'.self::ipKey($request)),
        ]);

        // City suggestion from a position: unauthenticated, so bounded per IP.
        RateLimiter::for('location-resolve', static fn ($request) => Limit::perMinute(20)->by('ip:'.self::ipKey($request)));

        RateLimiter::for('api', static fn ($request) => Limit::perMinute(120)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
        // Photo and story-media requests are image loads (one per card), so they get their own budget instead of using up 'api'.
        RateLimiter::for('member-media', static fn ($request) => Limit::perMinute(600)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
        // Chat reads are refetched whenever the other member sends, receives or reads a message, so they get their own budget instead of using up 'api'.
        RateLimiter::for('chat-read', static fn ($request) => Limit::perMinute(600)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
        foreach (['story-feed' => 60, 'story-upload' => 5, 'story-view' => 60, 'story-reaction' => 30, 'story-comment' => 15, 'story-report' => 5] as $name => $perMinute) {
            RateLimiter::for($name, static fn ($request) => Limit::perMinute($perMinute)
                ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
        }

        // Payment limiters (SEC-03). Two limits each: one per member (the cap, whatever IPs the member uses, so rotating IPs
        // cannot raise it) and one per member and IP, where the IP is the one Laravel resolved after trusted-proxy handling
        // ($request->ip(), so an X-Forwarded-For from an untrusted peer is ignored). Orders and demo purchases share one budget
        // (the `wallet-order` limiter), as they always did. The Razorpay webhook stays a plain IP-only throttle
        // (`throttle:600,1,razorpay-webhook`) because it is unauthenticated until the signature check.
        foreach (['wallet-order' => 10, 'wallet-verify' => 20, 'wallet-failure' => 20] as $name => $perMinute) {
            RateLimiter::for($name, static function ($request) use ($perMinute): array {
                $member = 'user:'.($request->user()?->getAuthIdentifier() ?? 'guest');

                return [
                    Limit::perMinute($perMinute)->by($member),
                    Limit::perMinute($perMinute)->by($member.'|ip:'.self::ipKey($request)),
                ];
            });
        }

        ResetPassword::createUrlUsing(static fn ($user, string $token): string => route('admin.password.reset', [
            'token' => $token,
            'email' => $user->getEmailForPasswordReset(),
        ]));
    }

    /** Links built from the request (admin password reset mail) must not take their host from a spoofable Host header. */
    private function pinCanonicalUrlInProduction(): void
    {
        if (! $this->app->isProduction()) {
            return;
        }

        $appUrl = rtrim((string) config('app.url'), '/');
        if ($appUrl === '') {
            return;
        }

        URL::forceRootUrl($appUrl);
        if (str_starts_with($appUrl, 'https://')) {
            URL::forceScheme('https');
        }
    }

    /** IPv4 as is; IPv6 collapsed to its /64 prefix, since one subscriber controls a whole /64. */
    private static function ipKey($request): string
    {
        $ip = (string) $request->ip();
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return $ip;
        }
        $packed = inet_pton($ip);
        if ($packed !== false && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            // IPv4-mapped (::ffff:a.b.c.d): key on the plain IPv4 address, not the shared ::/64 prefix.
            return (string) inet_ntop(substr($packed, 12));
        }

        return $packed === false ? $ip : bin2hex(substr($packed, 0, 8)).'::/64';
    }
}
