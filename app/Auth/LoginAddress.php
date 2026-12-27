<?php

declare(strict_types=1);

namespace App\Auth;

use App\Models\Member;
use App\Rules\NewLoginId;
use Illuminate\Database\Eloquent\Builder;

/**
 * Finds a member by the login ID or the address typed at a sign-in or a password reset. A domain in other letters has
 * two spellings of one mailbox, and which one arrives depends on the browser: Chromium sends the
 * punycode of what was typed, Firefox the letters (docs/internals/text-comparison.md, "Identifiers").
 */
final class LoginAddress
{
    /** @param  Builder<Member>  $members */
    public static function member(Builder $members, string $typed): ?Member
    {
        if (! str_contains($typed, '@')) {
            $holder = (clone $members)->where('login_id', NewLoginId::normalized($typed))->first();
            // An address OpenPNE 3 stored may have no "@".
            $addressed = $members->where('email', $typed)->first();

            return $holder ?? $addressed;
        }

        $other = self::otherSpelling($typed);
        $holder = (clone $members)->where('email', $typed)->first();

        // Asked even when it is not needed, so that both answers cost the same.
        $otherHolder = $other === null ? null : $members->where('email', $other)->first();

        return $holder ?? $otherHolder;
    }

    /**
     * Null unless the two spellings lead to each other, so that a domain has two and no more: one that
     * only maps to another is not a way to write it.
     */
    private static function otherSpelling(string $address): ?string
    {
        $at = strrpos($address, '@');

        if ($at === false || ! mb_check_encoding($address, 'UTF-8')) {
            return null;
        }

        $domain = mb_strtolower(substr($address, $at + 1));

        if ($domain === '') {
            return null;
        }

        $ascii = idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
        $letters = $ascii === false ? false : idn_to_utf8($ascii, IDNA_NONTRANSITIONAL_TO_UNICODE, INTL_IDNA_VARIANT_UTS46);

        return match (true) {
            $letters === false, $ascii === $letters => null,
            $domain === $ascii => substr($address, 0, $at + 1).$letters,
            $domain === $letters => substr($address, 0, $at + 1).$ascii,
            default => null,
        };
    }
}
