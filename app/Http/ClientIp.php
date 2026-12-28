<?php

namespace App\Http;

use Illuminate\Http\Request;

/**
 * Who a per-address limit counts (#7182). One person with IPv6 has a whole /64 of addresses, so
 * counting each address alone would be no limit at all.
 */
class ClientIp
{
    public static function key(Request $request): string
    {
        return self::group((string) $request->ip());
    }

    /** An IPv4 address as it is, an IPv6 one as its /64. */
    public static function group(string $ip): string
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? inet_pton($ip) : false;

        if ($packed === false) {
            return $ip;
        }

        // ::ffff:203.0.113.7 is an IPv4 address: its /64 would be everyone's.
        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }

        return inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8)).'/64';
    }
}
