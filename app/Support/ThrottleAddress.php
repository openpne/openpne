<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The client address a rate limit counts by. One IPv6 subscriber holds at least a /64, so an IPv6
 * address counts as its /64; an address that only carries an IPv4 one counts as that IPv4 address.
 * For a limit's key alone: a log names the address itself.
 */
final class ThrottleAddress
{
    /**
     * IPv4-mapped (::ffff:0:0/96) and NAT64 (64:ff9b::/96, and /96 prefixes under 64:ff9b:1::/48), where
     * every IPv4 client shares one /64. A translator's own prefix cannot be told from the address.
     */
    private const CARRIES_IPV4 = ["\0\0\0\0\0\0\0\0\0\0\xff\xff", "\0\x64\xff\x9b\0\0\0\0\0\0\0\0", "\0\x64\xff\x9b\0\x01"];

    public static function of(Request $request): string
    {
        return self::fromIp((string) $request->ip());
    }

    public static function fromIp(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $ip;
        }

        $bytes = (string) inet_pton($ip);
        foreach (self::CARRIES_IPV4 as $prefix) {
            if (str_starts_with($bytes, $prefix)) {
                return (string) inet_ntop(substr($bytes, 12));
            }
        }

        return inet_ntop(substr($bytes, 0, 8).str_repeat("\0", 8)).'/64';
    }
}
