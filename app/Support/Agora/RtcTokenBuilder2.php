<?php

declare(strict_types=1);

namespace App\Support\Agora;

/*
 * Port of the Agora AccessToken2 (token version 007) RTC implementation.
 * Source: https://github.com/AgoraIO/Tools/tree/master/DynamicKey/AgoraDynamicKey/php
 *
 * MIT License
 *
 * Copyright (c) 2023 Agora Community
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in all
 * copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
 * SOFTWARE.
 *
 * Adapted for Luvzy: namespaced, typed, RTC service only; the packed byte format is unchanged.
 */

/** Builds Agora RTC AccessToken2 strings. */
final class RtcTokenBuilder2
{
    /** Voice/video call or broadcaster: join and publish. */
    public const ROLE_PUBLISHER = 1;

    /** Audience: join only. */
    public const ROLE_SUBSCRIBER = 2;

    /**
     * @param  int  $tokenExpire  seconds from now until the token expires
     * @param  int  $privilegeExpire  seconds from now until the privileges expire
     * @param  bool  $allowVideo  whether this call authorizes video publishing
     */
    public static function buildTokenWithUid(string $appId, string $appCertificate, string $channelName, int|string $uid, int $role, int $tokenExpire, int $privilegeExpire = 0, ?int $issueTs = null, bool $allowVideo = true): string
    {
        return self::buildTokenWithUserAccount($appId, $appCertificate, $channelName, (string) $uid, $role, $tokenExpire, $privilegeExpire, $issueTs, $allowVideo);
    }

    public static function buildTokenWithUserAccount(string $appId, string $appCertificate, string $channelName, string $account, int $role, int $tokenExpire, int $privilegeExpire = 0, ?int $issueTs = null, bool $allowVideo = true): string
    {
        $token = new AccessToken2($appId, $appCertificate, $tokenExpire, $issueTs);
        $serviceRtc = new ServiceRtc($channelName, $account);

        $serviceRtc->addPrivilege(ServiceRtc::PRIVILEGE_JOIN_CHANNEL, $privilegeExpire);
        if ($role === self::ROLE_PUBLISHER) {
            $serviceRtc->addPrivilege(ServiceRtc::PRIVILEGE_PUBLISH_AUDIO_STREAM, $privilegeExpire);
            if ($allowVideo) {
                $serviceRtc->addPrivilege(ServiceRtc::PRIVILEGE_PUBLISH_VIDEO_STREAM, $privilegeExpire);
            }
            $serviceRtc->addPrivilege(ServiceRtc::PRIVILEGE_PUBLISH_DATA_STREAM, $privilegeExpire);
        }
        $token->addService($serviceRtc);

        return $token->build();
    }
}
