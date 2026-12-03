<?php

declare(strict_types=1);

namespace App\Outbound;

/**
 * libcurl reads a host such as `127.1` or `0x7f.0.0.1` as an IPv4 address and dials it without a lookup,
 * so a host `inet_pton()` does not accept is refused when it ends in a number (URL Standard, host parsing).
 */
final class NumericHost
{
    /** Wider than libcurl's reading (only the last label is examined), and an engine or mapping error also answers true. */
    public static function readsAsIpv4(string $host): bool
    {
        $host = rawurldecode($host);
        $nonAscii = preg_match('/[\x80-\xff]/', $host);

        if ($nonAscii === false) {
            return true;
        }

        if ($nonAscii === 1) {
            try {
                // libcurl passes the decoded host, mapped by UTS46, to a resolver that reads numeric forms as addresses.
                $host = idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
            } catch (\ValueError) {
                return true;
            }

            if ($host === false) {
                return true;
            }
        }

        $labels = explode('.', rtrim($host, '.'));

        // Linear on purpose: a backtracking IPv4 grammar gives up on a long zero-padded label.
        return preg_match('/\A(?:[0-9]+|0x[0-9a-f]*)\z/i', end($labels)) !== 0;
    }
}
