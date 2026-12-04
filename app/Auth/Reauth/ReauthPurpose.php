<?php

namespace App\Auth\Reauth;

use App\Auth\AdminEntry;
use App\Auth\ReauthWindow;
use App\Features\AiAccount\AiTokenReauth;
use App\Features\Member\MemberConfigCategory;
use App\Features\Member\MfaSetupReauth;
use App\Features\Member\PasskeyReauth;
use App\Mcp\OAuth\ConnectionReauth;
use App\Mcp\OAuth\ConsentReauth;
use App\Models\Member;

/**
 * One case per step-up, so a proof given for one never opens another
 * (docs/internals/security.md, "Member re-authentication").
 */
enum ReauthPurpose: string
{
    case MfaSetup = 'mfa-setup';
    case MfaDisable = 'mfa-disable';
    case MfaRecoveryCodes = 'mfa-recovery-codes';
    case PasskeyAdd = 'passkey-add';
    case PasskeyRemove = 'passkey-remove';
    case PasswordChange = 'password-change';
    case EmailChange = 'email-change';
    case Withdrawal = 'withdrawal';
    case AiAccountDelete = 'ai-account-delete';
    case AiToken = 'ai-token';
    case OAuthConsent = 'oauth-consent';
    case OAuthConnectionRevoke = 'oauth-connection-revoke';
    case AdminEntry = 'admin-entry';

    /** What a passkey proof for this purpose must still match when it is spent, beyond its member. */
    public function binding(Member $member): string
    {
        return $this === self::AdminEntry ? AdminEntry::binding($member) : '';
    }

    /**
     * Seconds a grant lasts, for the purposes whose check issues one (docs/internals/security.md,
     * "Grants"); null where the proof still rides on the operation's own request.
     */
    public function grantSeconds(): ?int
    {
        return match ($this) {
            self::EmailChange => 600,
            default => null,
        };
    }

    /** Passed where a grant is offered, issued and claimed, so a check never outlives the purpose's own gate. */
    public function admits(Member $member, ?string $subject): bool
    {
        return match ($this) {
            self::EmailChange => $subject === null,
            default => false,
        };
    }

    /** Where a Classic check returns to: fixed per purpose, never taken from the request. */
    public function classicReturnUrl(): string
    {
        return match ($this) {
            self::EmailChange => route('member.config', ['category' => 'email']),
            default => route('member.config'),
        };
    }

    /** The settings category a Classic check is shown under, for the purposes started from one. */
    public function configCategory(): ?MemberConfigCategory
    {
        return match ($this) {
            self::EmailChange => MemberConfigCategory::Email,
            default => null,
        };
    }

    /** The Modern page whose dialog does this check. */
    public function modernUrl(): string
    {
        return match ($this) {
            self::EmailChange => route('member.config.email.edit'),
            default => route('member.config'),
        };
    }

    public function confirmLead(): string
    {
        return match ($this) {
            self::EmailChange => __('Before you change your email address, we will confirm it is you.'),
            default => __('Please confirm it is you.'),
        };
    }

    /** @return class-string<ReauthWindow>|null */
    public function window(): ?string
    {
        return match ($this) {
            self::MfaSetup => MfaSetupReauth::class,
            self::PasskeyAdd => PasskeyReauth::class,
            self::AiToken => AiTokenReauth::class,
            self::OAuthConsent => ConsentReauth::class,
            self::OAuthConnectionRevoke => ConnectionReauth::class,
            default => null,
        };
    }
}
