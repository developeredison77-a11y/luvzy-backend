<?php

declare(strict_types=1);

namespace App\Support;

/** Coarse network of an IP address (IPv4 /24, IPv6 /64), used to compare sign-up networks without keeping the exact address. */
final class IpPrefix
{
    public static function of(?string $ip): ?string
    {
        $ip = trim((string) $ip);
        if ($ip === '') {
            return null;
        }
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return null;
        }
        // IPv4-mapped IPv6 (::ffff:a.b.c.d) is an IPv4 address.
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            $packed = substr($packed, 12);
        }
        if (strlen($packed) === 4) {
            return implode('.', array_slice(array_values(unpack('C*', $packed)), 0, 3)).'.0/24';
        }

        $network = inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8));

        return $network === false ? null : $network.'/64';
    }
}
