<?php

declare(strict_types=1);

namespace App\Auth;

use App\Models\Member;

/** Finds a member by an address that somebody else has confirmed, with no password beside it. */
final class VouchedAddress
{
    public static function member(string $address): ?Member
    {
        $member = LoginAddress::member(Member::query(), $address);

        return $member !== null && self::spelling((string) $member->email) === self::spelling($address) ? $member : null;
    }

    /**
     * Compared here again: some databases find an address by one that only looks alike (docs/internals/text-comparison.md,
     * "Identifiers"), which is no harm to someone who types a password too.
     */
    private static function spelling(string $address): string
    {
        $address = strtolower($address);
        $at = (int) strrpos($address, '@');
        $domain = substr($address, $at + 1);

        // Longer than a domain may be, it has no other spelling.
        return substr($address, 0, $at + 1).((strlen($domain) > 253 ? false : idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46)) ?: $domain);
    }
}
