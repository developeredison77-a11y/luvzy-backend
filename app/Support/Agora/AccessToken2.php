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

/** Token version 007 builder/parser (RTC service only; other service types stop parsing, as upstream does for unknown types). */
final class AccessToken2
{
    public const VERSION = '007';

    public const VERSION_LENGTH = 3;

    public int $issueTs;

    public int $salt;

    /** @var list<Service> */
    public array $services = [];

    private string $signature = '';

    private string $signingInfo = '';

    private bool $parsed = false;

    public function __construct(public string $appId = '', public string $appCert = '', public int $expire = 900, ?int $issueTs = null)
    {
        $this->issueTs = $issueTs ?? time();
        $this->salt = random_int(1, 99999999);
    }

    public function addService(Service $service): void
    {
        $this->services[] = $service;
    }

    /** @return list<Service> */
    public function getServices(int $serviceType): array
    {
        return array_values(array_filter($this->services, static fn (Service $service): bool => $service->getServiceType() === $serviceType));
    }

    /** Build the token, or an empty string when the app id/certificate are not 32 hex characters or no service was added. */
    public function build(): string
    {
        if (! self::isUuid($this->appId) || ! self::isUuid($this->appCert) || count($this->services) === 0) {
            return '';
        }

        $signing = $this->getSign();
        $services = $this->servicesForPacking();
        $data = Util::packString($this->appId).Util::packUint32($this->issueTs).Util::packUint32($this->expire)
            .Util::packUint32($this->salt).Util::packUint16(count($services));
        foreach ($services as $service) {
            $data .= $service->pack();
        }

        $signature = hash_hmac('sha256', $data, $signing, true);

        return self::getVersion().base64_encode(zlib_encode(Util::packString($signature).$data, ZLIB_ENCODING_DEFLATE));
    }

    public function getSign(?string $appCertificate = null): string
    {
        $certificate = $appCertificate ?? $this->appCert;
        $hh = hash_hmac('sha256', $certificate, Util::packUint32($this->issueTs), true);

        return hash_hmac('sha256', $hh, Util::packUint32($this->salt), true);
    }

    public static function getVersion(): string
    {
        return self::VERSION;
    }

    public static function isUuid(string $str): bool
    {
        return strlen($str) === 32 && ctype_xdigit($str);
    }

    public function parse(string $token): bool
    {
        $this->parsed = false;
        $this->appId = '';
        $this->issueTs = 0;
        $this->expire = 0;
        $this->salt = 0;
        $this->services = [];
        $this->signature = '';
        $this->signingInfo = '';

        if (! str_starts_with($token, self::getVersion())) {
            return false;
        }

        $decoded = base64_decode(substr($token, self::VERSION_LENGTH), true);
        $data = $decoded === false ? false : @zlib_decode($decoded);
        if ($data === false) {
            return false;
        }

        $this->signature = Util::unpackString($data);
        $this->signingInfo = $data;
        $this->appId = Util::unpackString($data);
        $this->issueTs = Util::unpackUint32($data);
        $this->expire = Util::unpackUint32($data);
        $this->salt = Util::unpackUint32($data);
        $serviceNum = Util::unpackUint16($data);

        for ($i = 0; $i < $serviceNum; $i++) {
            $serviceType = Util::unpackUint16($data);
            if ($serviceType !== ServiceRtc::SERVICE_TYPE) {
                break;
            }
            $service = new ServiceRtc;
            $service->unpack($data);
            $this->addService($service);
        }

        $this->parsed = true;

        return true;
    }

    public function verifySignature(string $appCertificate): bool
    {
        if (! $this->parsed || $this->signature === '' || $this->signingInfo === '') {
            return false;
        }
        if (! self::isUuid($this->appId) || ! self::isUuid($appCertificate)) {
            return false;
        }

        $signature = hash_hmac('sha256', $this->signingInfo, $this->getSign($appCertificate), true);

        return hash_equals($this->signature, $signature);
    }

    /** @return list<Service> services ordered by type, preserving insertion order for duplicates */
    private function servicesForPacking(): array
    {
        $indexed = [];
        foreach ($this->services as $index => $service) {
            $indexed[] = ['index' => $index, 'service' => $service];
        }
        usort($indexed, static function (array $left, array $right): int {
            $leftType = $left['service']->getServiceType();
            $rightType = $right['service']->getServiceType();

            return $leftType === $rightType ? $left['index'] <=> $right['index'] : $leftType <=> $rightType;
        });

        return array_map(static fn (array $entry): Service => $entry['service'], $indexed);
    }
}
