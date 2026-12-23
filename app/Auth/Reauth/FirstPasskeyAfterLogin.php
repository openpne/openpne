<?php

declare(strict_types=1);

namespace App\Auth\Reauth;

use App\Models\Member;
use Illuminate\Contracts\Session\Session;

/** Where a sign-in just made counts as the identity check for adding a passkey (docs/internals/security.md, "Member passkeys"). */
final class FirstPasskeyAfterLogin
{
    public const SECONDS = 300;

    /** Decides only for `$member` read FOR UPDATE in the caller's transaction; an unlocked call picks what a page offers. */
    public static function counts(Session $session, Member $member): bool
    {
        return ReauthLogin::signedInWithin($session, self::SECONDS)
            && ! $member->isAdministrator()
            // The registration is told by mail, which is what this leans on.
            && filled($member->email)
            && ! $member->passkeys()->exists();
    }
}
