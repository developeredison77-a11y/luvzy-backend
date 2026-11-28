<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Agora\AccessToken2;
use App\Support\Agora\RtcTokenBuilder2;
use App\Support\Agora\ServiceRtc;
use PHPUnit\Framework\TestCase;

/** Vectors come from the official AgoraIO/Tools AccessToken2 PHP test suite. */
final class AgoraAccessTokenTest extends TestCase
{
    private const APP_ID = '970CA35de60c44645bbae8a215061b33';

    private const APP_CERTIFICATE = '5CFd2fd1755d40ecb72977518be15d3b';

    private const CHANNEL = '7d72365eb983485397e3e3f9d460bdda';

    public function test_build_service_rtc_matches_the_official_vector(): void
    {
        $token = $this->deterministicToken('2882341273');

        $this->assertSame('007eJxTYBBbsMMnKq7p9Hf/HcIX5kce9b518kCiQgSr5Zrp4X1Tu6UUGCzNDZwdjU1TUs0Mkk1MzExMk5ISUy0SjQxNDcwMk4yN3b8IMEQwMTAwMoAwBIL4CgzmKeZGxmamqUmWFsYmFqbGluapxqnGaZYpJmYGSSkpiVwMRhYWRsYmhkbmxgDCaiTj', $token);
    }

    public function test_build_service_rtc_with_empty_uid_matches_the_official_vector(): void
    {
        $token = $this->deterministicToken('');

        $this->assertSame('007eJxTYLhzZP08Lxa1Pg57+TcXb/3cZ3wi4V6kbpbOog0G2dOYk20UGCzNDZwdjU1TUs0Mkk1MzExMk5ISUy0SjQxNDcwMk4yN3b8IMEQwMTAwMoAwBIL4CgzmKeZGxmamqUmWFsYmFqbGluapxqnGaZYpJmYGSSkpiQwMADacImo=', $token);
    }

    public function test_publisher_token_round_trips_with_expected_claims_and_signature(): void
    {
        $token = RtcTokenBuilder2::buildTokenWithUid(self::APP_ID, self::APP_CERTIFICATE, self::CHANNEL, 2882341273, RtcTokenBuilder2::ROLE_PUBLISHER, 600, 600);

        $parsed = new AccessToken2;
        $this->assertTrue($parsed->parse($token));
        $this->assertSame(self::APP_ID, $parsed->appId);
        $this->assertSame(600, $parsed->expire);
        $rtc = $parsed->getServices(ServiceRtc::SERVICE_TYPE)[0];
        $this->assertSame(self::CHANNEL, $rtc->channelName);
        $this->assertSame('2882341273', $rtc->uid);
        $this->assertSame([
            ServiceRtc::PRIVILEGE_JOIN_CHANNEL => 600,
            ServiceRtc::PRIVILEGE_PUBLISH_AUDIO_STREAM => 600,
            ServiceRtc::PRIVILEGE_PUBLISH_VIDEO_STREAM => 600,
            ServiceRtc::PRIVILEGE_PUBLISH_DATA_STREAM => 600,
        ], $rtc->privileges);
        $this->assertTrue($parsed->verifySignature(self::APP_CERTIFICATE));
        $this->assertFalse($parsed->verifySignature('00000000000000000000000000000000'));
    }

    public function test_subscriber_token_only_joins(): void
    {
        $token = RtcTokenBuilder2::buildTokenWithUid(self::APP_ID, self::APP_CERTIFICATE, self::CHANNEL, 7, RtcTokenBuilder2::ROLE_SUBSCRIBER, 300, 300);

        $parsed = new AccessToken2;
        $this->assertTrue($parsed->parse($token));
        $this->assertSame([ServiceRtc::PRIVILEGE_JOIN_CHANNEL => 300], $parsed->getServices(ServiceRtc::SERVICE_TYPE)[0]->privileges);
    }

    public function test_invalid_credentials_or_services_produce_no_token(): void
    {
        $this->assertSame('', RtcTokenBuilder2::buildTokenWithUid('not-an-app-id', self::APP_CERTIFICATE, self::CHANNEL, 1, RtcTokenBuilder2::ROLE_PUBLISHER, 60, 60));
        $this->assertSame('', RtcTokenBuilder2::buildTokenWithUid(self::APP_ID, 'short', self::CHANNEL, 1, RtcTokenBuilder2::ROLE_PUBLISHER, 60, 60));
        $this->assertSame('', (new AccessToken2(self::APP_ID, self::APP_CERTIFICATE, 60))->build());
    }

    public function test_parse_rejects_garbage(): void
    {
        $parsed = new AccessToken2;
        $this->assertFalse($parsed->parse('006abc'));
        $this->assertFalse($parsed->parse('007!!!not-base64!!!'));
        $this->assertFalse($parsed->verifySignature(self::APP_CERTIFICATE));
    }

    private function deterministicToken(string $uid): string
    {
        $token = new AccessToken2(self::APP_ID, self::APP_CERTIFICATE, 600);
        $token->issueTs = 1111111;
        $token->salt = 1;
        $service = new ServiceRtc(self::CHANNEL, $uid);
        $service->addPrivilege(ServiceRtc::PRIVILEGE_JOIN_CHANNEL, 600);
        $token->addService($service);

        return $token->build();
    }
}
