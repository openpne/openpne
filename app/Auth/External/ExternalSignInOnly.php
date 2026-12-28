<?php

declare(strict_types=1);

namespace App\Auth\External;

use App\Features\Member\ExternalAccounts;
use App\Models\Member;

/** A site that only its identity providers sign anyone in to (docs/internals/security.md, "External sign-in only"). */
final class ExternalSignInOnly
{
    /** Not while no provider can be used, when a half-written `.env` would shut everyone out. */
    public static function inForce(): bool
    {
        return filter_var(config('openpne.external_sign_in_only'), FILTER_VALIDATE_BOOL) && Provider::all() !== [];
    }

    /**
     * Whether the member's password is what an identity check asks for. Here it stays so for one with no account that signs
     * them in, who could not pass a check to connect one otherwise.
     */
    public static function asksPasswordOf(Member $member): bool
    {
        return filled($member->getAuthPassword()) && ! self::passesOverPasswordOf($member);
    }

    /** Whether the member has a password that no longer proves anything. */
    public static function passesOverPasswordOf(Member $member): bool
    {
        return filled($member->getAuthPassword()) && self::inForce() && ExternalAccounts::usable($member) !== [];
    }

    /** What a page about passwords, or one that takes them, answers instead. */
    public static function notice(): string
    {
        return __('Please sign in with :names.', ['names' => implode(', ', array_column(Provider::all(), 'name'))]);
    }
}
