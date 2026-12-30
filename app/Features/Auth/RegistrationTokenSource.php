<?php

namespace App\Features\Auth;

/**
 * How a pending registration token was issued. Stored on `registration_tokens.source` and checked
 * against the current RegistrationMode at completion, so a token only completes in a mode that would
 * still issue it (see RegistrationMode::allows).
 */
enum RegistrationTokenSource: string
{
    case Selfservice = 'self';      // The registrant requested it themselves at /register (open mode only).
    case MemberInvite = 'member_invite'; // A member invited the address; completion auto-friends the inviter while friends are on.
    case InviteLink = 'invite_link';     // The registrant asked for it on an invite link a member handed out; no friendship follows.
    case AdminInvite = 'admin_invite';   // An administrator invited the address, or an operator did with openpne:member:invite.
    case Provider = 'provider';     // An identity provider the operator lets register its people signed them in (docs/internals/security.md, "Members by signing in").
    case AdminRoleInvite = 'admin_role_invite'; // An operator invited the address to be an administrator, with openpne:admin:invite.

    /** Sent to an address someone chose to invite. */
    public const PERSONAL = [self::MemberInvite, self::AdminInvite, self::AdminRoleInvite];

    public function label(): string
    {
        return match ($this) {
            self::Selfservice => __('Sign-up request'),
            self::MemberInvite => __('Member invite'),
            self::InviteLink => __('Invite link'),
            self::AdminInvite => __('Admin invite'),
            self::Provider => __('Sign-in with an external account'),
            self::AdminRoleInvite => __('Administrator role invite'),
        };
    }
}
