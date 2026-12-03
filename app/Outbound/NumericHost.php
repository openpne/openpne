<?php

declare(strict_types=1);

namespace App\Outbound;

use League\Uri\Exceptions\MissingFeature;
use League\Uri\IPv4\Converter;

/**
 * libcurl reads a host such as `127.1` or `0x7f.0.0.1` as an IPv4 address and dials it without a lookup,
 * so a host `inet_pton()` does not accept must still be refused when the URL Standard's IPv4 parser does.
 */
final class NumericHost
{
    /** True also when the parser cannot run (32-bit PHP without gmp or bcmath), so callers fail closed. */
    public static function readsAsIpv4(string $host): bool
    {
        try {
            return Converter::fromEnvironment()->toDecimal(rtrim(strtolower($host), '.')) !== null;
        } catch (MissingFeature) {
            return true;
        }
    }
}
