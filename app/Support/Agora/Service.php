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

/** Common service type and privilege payload of an AccessToken2. */
abstract class Service
{
    /** @var array<int,int> */
    public array $privileges = [];

    public function __construct(public int $type) {}

    public function addPrivilege(int $privilege, int $expire): void
    {
        $this->privileges[$privilege] = $expire;
    }

    public function getServiceType(): int
    {
        return $this->type;
    }

    public function pack(): string
    {
        return Util::packUint16($this->type).Util::packMapUint32($this->privileges);
    }

    public function unpack(string &$data): void
    {
        $this->privileges = Util::unpackMapUint32($data);
    }
}
