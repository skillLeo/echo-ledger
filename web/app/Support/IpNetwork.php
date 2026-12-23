<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The network an address counts for in the limits per network (new accounts and free trials a day): an IPv4 address
 * as it is, an IPv4-mapped IPv6 address (`::ffff:203.0.113.7`) as its IPv4, and an IPv6 address by its /64. A home or a
 * server gets a whole /64 and may take a new address inside it for every request, so a limit on the full address would
 * not hold.
 */
final class IpNetwork
{
    public static function of(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $ip;
        }
        $bytes = (string) inet_pton($ip);
        if (str_starts_with($bytes, str_repeat("\0", 10)."\xff\xff")) {
            return (string) inet_ntop(substr($bytes, 12));
        }

        return inet_ntop(substr($bytes, 0, 8).str_repeat("\0", 8)).'/64';
    }
}
