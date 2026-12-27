<?php

declare(strict_types=1);

namespace App\Rules;

use App\Outbound\NumericHost;
use Closure;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The shape a push may be sent to: an address literal or a single-label host is refused because every
 * real push service is a dotted name and both are shapes an internal target hides behind. A host in
 * capitals, a written-out port or a character that has to be escaped is refused because no browser spells
 * one, and the send's report, which spells the address its own way, would not find its row. Shape only; a name that resolves inward is
 * the transport's problem (docs/internals/outbound-http.md, "The push endpoint seam").
 */
final class PushEndpoint implements ValidationRule
{
    /** The column's width, in bytes — one per character, the rule being ASCII. */
    public const MAX_LENGTH = 1024;

    /** @param  bool  $onlyToRemove  accepts what an earlier rule stored as well, so that such a row stays removable */
    public function __construct(private readonly bool $onlyToRemove = false) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! ($this->onlyToRemove ? self::couldBeStored($value) : self::accepts($value))) {
            $fail('validation.url')->translate();
        }
    }

    /** Asked at registration and again at each send, since a row may be older than the rule. */
    public static function accepts(string $url): bool
    {
        if (! self::couldBeStored($url)) {
            return false;
        }

        $parts = (array) parse_url($url);
        $host = (string) ($parts['host'] ?? '');

        return ! isset($parts['port'])
            && preg_match('/\A[a-z0-9._-]+\z/', $host) === 1
            && ! NumericHost::readsAsIpv4($host)
            && (string) new Uri($url) === $url;
    }

    private static function couldBeStored(string $url): bool
    {
        // Printable ASCII (RFC 3986), matched with \z rather than $, which admits a final newline.
        if (preg_match('/\A[\x21-\x7e]{1,'.self::MAX_LENGTH.'}\z/', $url) !== 1) {
            return false;
        }

        $parts = parse_url($url);

        if ($parts === false || ($parts['scheme'] ?? null) !== 'https') {
            return false;
        }

        if (isset($parts['user']) || isset($parts['pass']) || ($parts['port'] ?? 443) !== 443) {
            return false;
        }

        $host = $parts['host'] ?? '';

        // parse_url keeps an IPv6 literal's brackets.
        return $host !== ''
            && str_contains($host, '.')
            && filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) === false;
    }
}
