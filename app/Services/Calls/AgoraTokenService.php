<?php

declare(strict_types=1);

namespace App\Services\Calls;

use App\Models\CallSession;
use App\Models\User;
use App\Support\Agora\AccessToken2;
use App\Support\Agora\RtcTokenBuilder2;
use Illuminate\Support\Carbon;

/** Issues Agora RTC publisher tokens. The certificate and issued tokens are never logged. */
final class AgoraTokenService
{
    public function enabled(): bool
    {
        return AccessToken2::isUuid($this->appId() ?? '') && AccessToken2::isUuid($this->certificate());
    }

    public function paidReady(): bool
    {
        return config('agora.paid_enforcement_verified') === true
            && $this->enabled()
            && $this->configuredString('agora.rest.customer_id')
            && $this->configuredString('agora.rest.customer_secret')
            && $this->configuredString('agora.ncs_secret');
    }

    public function appId(): ?string
    {
        $appId = config('agora.app_id');

        return is_string($appId) && $appId !== '' ? $appId : null;
    }

    public function tokenTtl(): int
    {
        return max(60, (int) config('agora.token_ttl', 3600));
    }

    /**
     * Publisher credentials for one participant. uid is the member's user id.
     *
     * @return array{app_id:string,channel:string,uid:int,token:string,expires_at:string}
     *
     * @throws CallException 503 when Agora is not configured
     */
    public function rtcFor(CallSession $call, User $user): array
    {
        if (! $this->enabled()) {
            throw CallException::notConfigured();
        }

        if ($call->is_billable && ! $this->paidReady()) {
            throw CallException::notConfigured();
        }

        $issueTs = now()->getTimestamp();
        $ttl = $this->ttlFor($call, $issueTs);
        $token = RtcTokenBuilder2::buildTokenWithUid(
            (string) $this->appId(),
            $this->certificate(),
            $call->channel_name,
            (int) $user->getKey(),
            RtcTokenBuilder2::ROLE_PUBLISHER,
            $ttl,
            $ttl,
            $issueTs,
            $call->type === 'video',
        );
        if ($token === '') {
            throw CallException::notConfigured();
        }

        return [
            'app_id' => (string) $this->appId(),
            'channel' => $call->channel_name,
            'uid' => (int) $user->getKey(),
            'token' => $token,
            'expires_at' => Carbon::createFromTimestamp($issueTs + $ttl)->toIso8601String(),
        ];
    }

    /** Paid privileges must expire no later than the funded horizon. */
    public function ttlFor(CallSession $call, ?int $issueTs = null): int
    {
        $ttl = $this->tokenTtl();
        if (! $call->is_billable) {
            return $ttl;
        }

        $remaining = $call->funded_until?->getTimestamp() - ($issueTs ?? now()->getTimestamp());
        if ($call->status !== CallSession::STATUS_ONGOING || $call->funded_until === null || $remaining <= 0) {
            throw CallException::conflict(__('errors.calls.accept_before_join'));
        }

        return min($ttl, $remaining);
    }

    private function configuredString(string $key): bool
    {
        $value = config($key);

        return is_string($value) && trim($value) !== '';
    }

    private function certificate(): string
    {
        $certificate = config('agora.app_certificate');

        return is_string($certificate) ? $certificate : '';
    }
}
