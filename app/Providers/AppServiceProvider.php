<?php

namespace App\Providers;

use App\Models\AdminUser;
use App\Services\Auth\ApiTxtSmsOtpSender;
use App\Services\Auth\LiveMemberSessions;
use App\Services\Auth\SmsOtpSender;
use App\Services\Auth\TwilioSmsOtpSender;
use App\Services\Payments\GooglePlay\Contracts\PlayAccessTokenProvider;
use App\Services\Payments\GooglePlay\GooglePlayAccessTokenProvider;
use App\Services\Payments\GooglePlay\GooglePlayClient;
use App\Services\Push\FcmAccessTokenProvider;
use App\Services\Push\FcmClient;
use App\Services\Push\GoogleServiceAccountTokenProvider;
use App\Support\Auth\ClientIp;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Scoped: flushed per request and per queue job, so the decoded session scan is never stale across them.
        $this->app->scoped(LiveMemberSessions::class);
        // Also dropped when a request terminates, for hosts that run several requests on one container (and feature tests).
        $this->app->terminating(static fn () => app()->forgetInstance(LiveMemberSessions::class));
        // Resolved per call, so APITXT_API_ENABLE decides the SMS provider at send time (and tests can flip the config).
        $this->app->bind(SmsOtpSender::class, static fn ($app): SmsOtpSender => (bool) config('services.apitxt.enabled')
            ? $app->make(ApiTxtSmsOtpSender::class)
            : $app->make(TwilioSmsOtpSender::class));
        $this->app->singleton(FcmAccessTokenProvider::class, static fn ($app): FcmAccessTokenProvider => new GoogleServiceAccountTokenProvider(
            $app->make(CacheFactory::class)->store(),
            config('services.fcm.credentials'),
        ));
        $this->app->singleton(FcmClient::class, static fn ($app): FcmClient => new FcmClient(
            $app->make(FcmAccessTokenProvider::class),
            (string) config('services.fcm.project_id'),
        ));
        $this->app->singleton(PlayAccessTokenProvider::class, static fn ($app): PlayAccessTokenProvider => new GooglePlayAccessTokenProvider(
            $app->make(CacheFactory::class)->store(),
            config('services.google_play.service_account_json'),
        ));
        $this->app->singleton(GooglePlayClient::class, static fn ($app): GooglePlayClient => new GooglePlayClient(
            $app->make(PlayAccessTokenProvider::class),
        ));
    }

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

        // Legacy email/password endpoints (off by default). The email limit is only added when an email was sent, so no
        // request ever shares an empty key; the IP limit uses the collapsed IPv6 key.
        RateLimiter::for('customer-auth', static function ($request): array {
            $limits = [Limit::perMinute(30)->by('ip:'.self::ipKey($request))];
            $email = mb_strtolower((string) $request->input('email'));
            if ($email !== '') {
                $limits[] = Limit::perMinute(8)->by('email:'.hash('sha256', $email));
            }

            return $limits;
        });

        // OTP registration (website, app, mobile) carries a phone, not an email: key on the phone and the IP so one client
        // cannot use up the budget of everyone else.
        RateLimiter::for('customer-register', static function ($request): array {
            $limits = [Limit::perMinute(30)->by('ip:'.self::ipKey($request))];
            $phone = trim((string) $request->input('phone'));
            if ($phone !== '') {
                $limits[] = Limit::perMinute(8)->by('phone:'.hash('sha256', $phone).'|'.self::ipKey($request));
            }

            return $limits;
        });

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

        // App install registration for pushes: a few calls per sign-in/token refresh, bounded per member.
        RateLimiter::for('push-devices', static fn ($request) => Limit::perMinute(10)->by((string) ($request->user()?->getAuthIdentifier() ?? self::ipKey($request))));
        // Signed lock-screen decline. Runs after the signature check (see bootstrap/app.php), so it is keyed on the call.
        RateLimiter::for('push-decline', static function ($request): Limit {
            $call = $request->route('call');

            return Limit::perMinute(10)->by('call:'.($call instanceof Model ? $call->getKey() : $call));
        });

        // The incoming-call poll (every 3 s, plus hint polls) must never be starved by, nor starve, the shared 'api' budget.
        RateLimiter::for('calls-incoming', static fn ($request) => Limit::perMinute(90)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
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
        // (the `wallet-order` limiter), as they always did. `play-verify` (10 a minute) guards POST /wallet/play/purchases, which calls Google on every request; `wallet-verify` stays Razorpay-only. The Razorpay webhook stays a plain IP-only throttle
        // (`throttle:600,1,razorpay-webhook`) because it is unauthenticated until the signature check.
        foreach (['wallet-order' => 10, 'wallet-verify' => 20, 'wallet-failure' => 20, 'play-verify' => 10] as $name => $perMinute) {
            RateLimiter::for($name, static function ($request) use ($perMinute): array {
                $member = 'user:'.($request->user()?->getAuthIdentifier() ?? 'guest');

                // The global Google quota budget for `play-verify` is not here: GooglePlayPurchaseService::verify() spends it only
                // right before a Google call, so refused junk requests cannot drain it.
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
        return ClientIp::key($request);
    }
}
