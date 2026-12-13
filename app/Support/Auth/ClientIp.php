<?php

declare(strict_types=1);

namespace App\Support\Auth;

use Illuminate\Http\Request;

final class ClientIp
{
    /** IPv4 as is; IPv6 collapsed to its /64 prefix, since one subscriber controls a whole /64. */
    public static function key(Request $request): string
    {
        $ip = (string) $request->ip();
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return $ip;
        }
        $packed = inet_pton($ip);
        if ($packed !== false && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            // IPv4-mapped (::ffff:a.b.c.d): key on the plain IPv4 address, not the shared ::/64 prefix.
            return (string) inet_ntop(substr($packed, 12));
        }

        return $packed === false ? $ip : bin2hex(substr($packed, 0, 8)).'::/64';
    }
}
