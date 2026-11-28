<?php

declare(strict_types=1);

namespace App\Services\Calls;

use App\Jobs\BanCallChannel;
use App\Models\CallSession;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Agora RESTful "kicking rule" client. Banning a channel (cname only, join_channel) removes everyone in it and stops
 * any token we ever issued for it from joining again, so a finished call cannot be re-entered or listened to.
 * Credentials, the Authorization header and tokens are never logged.
 */
final class AgoraChannelControlService
{
    /** Agora accepts a ban length of 10 to 86430 seconds. */
    private const MIN_BAN_SECONDS = 10;

    private const MAX_BAN_SECONDS = 86430;

    /** Slack added on top of the longest token we issue, covering clock skew and an in-flight renewal. */
    private const BAN_MARGIN_SECONDS = 120;

    private const TIMEOUT_SECONDS = 10;

    private const MESSAGE_LIMIT = 120;

    public function enabled(): bool
    {
        return $this->appId() !== '' && $this->customerId() !== '' && $this->customerSecret() !== '';
    }

    /** Ban length: the longest token lifetime we can have issued, plus a margin, within Agora's limits. */
    public function banSeconds(): int
    {
        // Same floor as AgoraTokenService::tokenTtl(), so the ban always outlives the longest token.
        $ttl = max(60, (int) config('agora.token_ttl', 3600));

        return max(self::MIN_BAN_SECONDS, min(self::MAX_BAN_SECONDS, $ttl + self::BAN_MARGIN_SECONDS));
    }

    /**
     * Queue a channel ban for a call that has just reached a terminal state. Runs after the outermost transaction
     * commits (Laravel discards the callback when that attempt is rolled back, e.g. a deadlock retry), and only when
     * the REST credentials are configured.
     */
    public function queueBan(CallSession $call): void
    {
        if (! $this->enabled()) {
            return;
        }

        $callId = (int) $call->getKey();
        DB::afterCommit(static function () use ($callId): void {
            // The call is already ended and committed: a queue outage must not turn that into an error response.
            // The channel then stays open until its tokens expire, which the log line makes visible.
            try {
                BanCallChannel::dispatch($callId);
            } catch (Throwable $exception) {
                Log::error('Agora channel ban could not be queued.', ['call_id' => $callId, 'exception' => $exception::class]);
            }
        });
    }

    /** @throws AgoraChannelBanException */
    public function banChannel(string $channel): void
    {
        try {
            $response = Http::withBasicAuth($this->customerId(), $this->customerSecret())
                ->acceptJson()
                ->asJson()
                ->timeout(self::TIMEOUT_SECONDS)
                ->post(rtrim($this->baseUrl(), '/').'/dev/v1/kicking-rule', [
                    'appid' => $this->appId(),
                    'cname' => $channel,
                    'time' => $this->banSeconds(),
                    'privileges' => ['join_channel'],
                ]);
        } catch (ConnectionException) {
            // Not chained: the previous exception's text is not ours to control.
            throw new AgoraChannelBanException(null, true);
        }

        $status = $response->status();
        if ($status === 200 && $response->json('status') === 'success') {
            return;
        }

        $message = $response->json('message');
        $message = is_string($message) ? Str::limit(preg_replace('/\s+/', ' ', $message) ?? '', self::MESSAGE_LIMIT, '') : '';

        throw new AgoraChannelBanException($status, $status === 408 || $status === 429 || $status >= 500, $message);
    }

    private function appId(): string
    {
        return $this->setting('agora.app_id');
    }

    private function customerId(): string
    {
        return $this->setting('agora.rest.customer_id');
    }

    private function customerSecret(): string
    {
        return $this->setting('agora.rest.customer_secret');
    }

    private function baseUrl(): string
    {
        $url = $this->setting('agora.rest.base_url');

        return $url !== '' ? $url : 'https://api.agora.io';
    }

    private function setting(string $key): string
    {
        $value = config($key);

        return is_string($value) ? trim($value) : '';
    }
}
