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

/** Binary packing helpers for AccessToken2 (little-endian integers, 16-bit length-prefixed strings). */
final class Util
{
    public static function packUint16(int $x): string
    {
        return pack('v', $x);
    }

    public static function unpackUint16(string &$data): int
    {
        $up = unpack('v', substr($data, 0, 2));
        $data = substr($data, 2);

        return $up[1];
    }

    public static function packUint32(int $x): string
    {
        return pack('V', $x);
    }

    public static function unpackUint32(string &$data): int
    {
        $up = unpack('V', substr($data, 0, 4));
        $data = substr($data, 4);

        return $up[1];
    }

    public static function packString(string $str): string
    {
        return self::packUint16(strlen($str)).$str;
    }

    public static function unpackString(string &$data): string
    {
        $len = self::unpackUint16($data);
        $value = substr($data, 0, $len);
        $data = substr($data, $len);

        return $value;
    }

    /** @param array<int,int> $arr */
    public static function packMapUint32(array $arr): string
    {
        ksort($arr);
        $kv = '';
        foreach ($arr as $key => $val) {
            $kv .= self::packUint16($key).self::packUint32($val);
        }

        return self::packUint16(count($arr)).$kv;
    }

    /** @return array<int,int> */
    public static function unpackMapUint32(string &$data): array
    {
        $len = self::unpackUint16($data);
        $arr = [];
        for ($i = 0; $i < $len; $i++) {
            $key = self::unpackUint16($data);
            $arr[$key] = self::unpackUint32($data);
        }

        return $arr;
    }
}
