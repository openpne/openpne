<?php

namespace App\Auth\Reauth;

use App\Auth\AdminEntry;
use App\Auth\ReauthWindow;
use App\Features\Member\MemberConfigCategory;
use App\Features\Member\MfaSetupReauth;
use App\Features\Member\PasskeyReauth;
use App\Mcp\OAuth\ConnectionReauth;
use App\Mcp\OAuth\ConsentReauth;
use App\Models\Member;
use Illuminate\Support\Facades\Gate;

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
            self::EmailChange, self::PasswordChange => 600,
            self::Withdrawal, self::AiToken => 300,
            default => null,
        };
    }

    /** Passed where a grant is offered, issued and claimed, so a check never outlives the purpose's own gate. */
    public function admits(Member $member, ?string $subject): bool
    {
        return match ($this) {
            self::EmailChange, self::PasswordChange => $subject === null,
            // WithdrawalRequest's refusal, asked again before the check so it never issues a grant nothing can spend.
            self::Withdrawal => $subject === null && (int) $member->getKey() !== 1 && ! $member->isAdministrator() && $member->withdrawal_started_at === null,
            self::AiToken => ($account = self::aiAccount($subject)) !== null && Gate::forUser($member)->allows('manageAiAccount', $account),
            default => false,
        };
    }

    /** Where a Classic check returns to: fixed per purpose, never taken from the request. */
    public function classicReturnUrl(?string $subject = null): string
    {
        return match ($this) {
            self::EmailChange => route('member.config', ['category' => 'email']),
            self::PasswordChange => route('member.config', ['category' => 'password']),
            self::Withdrawal => route('member.config', ['category' => 'withdrawal']),
            self::AiToken => route('member.config.ai.show', ['member' => $subject]),
            default => route('member.config'),
        };
    }

    /** The settings category a Classic check is shown under, for the purposes started from one. */
    public function configCategory(): ?MemberConfigCategory
    {
        return match ($this) {
            self::EmailChange => MemberConfigCategory::Email,
            self::PasswordChange => MemberConfigCategory::Password,
            self::Withdrawal => MemberConfigCategory::Withdrawal,
            self::AiToken => MemberConfigCategory::Ai,
            default => null,
        };
    }

    /** The Modern page whose dialog does this check. */
    public function modernUrl(?string $subject = null): string
    {
        return match ($this) {
            self::EmailChange => route('member.config.email.edit'),
            self::PasswordChange => route('member.config.password.edit'),
            self::Withdrawal => route('member.config.withdrawal.edit'),
            self::AiToken => route('member.config.ai.show', ['member' => $subject]),
            default => route('member.config'),
        };
    }

    public function confirmLead(?string $subject = null): string
    {
        return match ($this) {
            self::EmailChange => __('Before you change your email address, we will confirm it is you.'),
            self::PasswordChange => __('Before you change your password, we will confirm it is you.'),
            self::Withdrawal => __('Before you withdraw, we will confirm it is you.'),
            self::AiToken => __('Before you issue an access token for :name, we will confirm it is you.', ['name' => (string) self::aiAccount($subject)?->name]),
            default => __('Please confirm it is you.'),
        };
    }

    /** The AI account an ai-token subject names, read only in its canonical form so one account has one subject. */
    private static function aiAccount(?string $subject): ?Member
    {
        return $subject !== null && preg_match('/^[1-9][0-9]{0,18}$/', $subject) === 1 ? Member::find((int) $subject) : null;
    }

    /** @return class-string<ReauthWindow>|null */
    public function window(): ?string
    {
        return match ($this) {
            self::MfaSetup => MfaSetupReauth::class,
            self::PasskeyAdd => PasskeyReauth::class,
            self::OAuthConsent => ConsentReauth::class,
            self::OAuthConnectionRevoke => ConnectionReauth::class,
            default => null,
        };
    }
}
