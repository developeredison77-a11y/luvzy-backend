<?php

declare(strict_types=1);

namespace App\Services\Payments\GooglePlay;

use App\Services\Payments\GooglePlay\Contracts\PlayAccessTokenProvider;
use Google\Auth\Credentials\ServiceAccountCredentials;
use Illuminate\Contracts\Cache\Repository;
use RuntimeException;

/** Service-account OAuth2 token for the androidpublisher scope, cached until five minutes before expiry. */
final class GooglePlayAccessTokenProvider implements PlayAccessTokenProvider
{
    public const SCOPE = 'https://www.googleapis.com/auth/androidpublisher';

    public const CACHE_KEY = 'google-play:access-token';

    private const SAFETY_SECONDS = 300;

    public function __construct(private readonly Repository $cache, private readonly ?string $credentialsPath) {}

    public function token(): string
    {
        $cached = $this->cache->get(self::CACHE_KEY);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        if ($this->credentialsPath === null || $this->credentialsPath === '' || ! is_file($this->credentialsPath) || ! is_readable($this->credentialsPath)) {
            throw new RuntimeException('Google Play credentials file is not configured or not readable.');
        }

        $json = json_decode((string) file_get_contents($this->credentialsPath), true);
        if (! is_array($json)) {
            throw new RuntimeException('Google Play credentials file is not valid JSON.');
        }

        $auth = (new ServiceAccountCredentials(self::SCOPE, $json))->fetchAuthToken();
        $token = (string) ($auth['access_token'] ?? '');
        if ($token === '') {
            throw new RuntimeException('Google Play OAuth token request returned no access token.');
        }

        $ttl = max(60, (int) ($auth['expires_in'] ?? 3600) - self::SAFETY_SECONDS);
        $this->cache->put(self::CACHE_KEY, $token, $ttl);

        return $token;
    }

    public function forget(): void
    {
        $this->cache->forget(self::CACHE_KEY);
    }
}
