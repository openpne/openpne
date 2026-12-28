<?php

declare(strict_types=1);

namespace App\Auth;

use App\Auth\External\ExternalSignInOnly;
use App\Features\Member\ExternalAccounts;
use App\Models\ExternalAccount;
use App\Models\Member;
use Illuminate\Validation\ValidationException;

/** What signs a member in, whose last must stay (docs/internals/security.md, "Without a password"). */
final class WaysIn
{
    public static function isLastPasskey(Member $member, int $passkeyId): bool
    {
        return blank($member->getAuthPassword()) && $member->passkeys()->whereKey($passkeyId)->exists() && ! $member->passkeys()->whereKeyNot($passkeyId)->exists() && ExternalAccounts::usable($member) === [];
    }

    /** False for an account of a provider that is no longer set up, which signs nobody in. */
    public static function isLastAccount(Member $member, ExternalAccount $account): bool
    {
        // Where nothing else signs anyone in, neither a password nor a passkey stands in for it.
        $others = ! ExternalSignInOnly::inForce() && (filled($member->getAuthPassword()) || $member->passkeys()->exists());

        return ! $others && ExternalAccounts::providerOf($account) !== null && count(array_unique(array_column(ExternalAccounts::usable($member), 'issuer'))) === 1;
    }

    /**
     * Asked again under the member's lock, where two of them may be taken away at once.
     *
     * @throws ValidationException
     */
    public static function keep(bool $last): void
    {
        if ($last) {
            throw ValidationException::withMessages(['current_password' => self::whyKept()]);
        }
    }

    public static function whyKept(): string
    {
        return ExternalSignInOnly::inForce()
            ? __('This is your only way to sign in, so it cannot be removed.')
            : __('This is your only way to sign in. Set a password first, or add another way.');
    }
}
