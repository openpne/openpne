<?php

namespace App\Auth\Reauth;

use App\Auth\AdminEntry;
use App\Auth\PassportKeys;
use App\Features\Member\Actions\EnableMemberMfa;
use App\Features\Member\MemberConfigCategory;
use App\Features\PasswordHelp\PasswordHelp;
use App\Models\Member;
use App\Models\Vendor\Passkey;
use App\Support\Feature;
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
    case PasswordHelpSetup = 'password-help-setup';
    case PasswordHelpGive = 'password-help-give';
    case AiAccountDelete = 'ai-account-delete';
    case AiToken = 'ai-token';
    case OAuthConsent = 'oauth-consent';
    case AdminEntry = 'admin-entry';

    /** What a passkey proof for this purpose must still match when it is spent, beyond its member. */
    public function binding(Member $member): string
    {
        return $this === self::AdminEntry ? AdminEntry::binding($member) : '';
    }

    /**
     * Seconds a grant lasts, for the purposes whose check issues one (docs/internals/security.md,
     * "Grants"); null where the proof rides on the operation's own request.
     */
    public function grantSeconds(): ?int
    {
        return match ($this) {
            self::EmailChange, self::PasswordChange, self::MfaSetup => 600,
            self::Withdrawal, self::AiToken, self::OAuthConsent, self::PasswordHelpSetup, self::PasswordHelpGive => 300,
            self::PasskeyAdd => 120,
            default => null,
        };
    }

    public function hasCheckPage(): bool
    {
        return $this->grantSeconds() !== null || $this->runsOnCheck();
    }

    /** True where submitting the check is the operation itself (docs/internals/security.md, "Member re-authentication"). */
    public function runsOnCheck(): bool
    {
        return in_array($this, [self::MfaDisable, self::MfaRecoveryCodes, self::PasskeyRemove, self::AiAccountDelete], true);
    }

    /** True where a proof is bound to one target, which a proof for another never stands in for. */
    public function takesSubject(): bool
    {
        return in_array($this, [self::PasskeyRemove, self::AiAccountDelete, self::AiToken], true);
    }

    /**
     * Passed where a check is offered, a grant issued and claimed, and a passkey ceremony begun, so a
     * check never outlives the purpose's own gate.
     */
    public function admits(Member $member, ?string $subject): bool
    {
        // docs: nobody adds a way in, or takes one away, while a helper's reset can still be undone.
        if (in_array($this, [self::EmailChange, self::MfaSetup, self::PasskeyAdd, self::PasskeyRemove, self::MfaDisable, self::MfaRecoveryCodes, self::Withdrawal, self::PasswordHelpSetup], true)
            && PasswordHelp::serves($member) && PasswordHelp::hold($member) !== null) {
            return false;
        }

        return match ($this) {
            self::PasswordHelpSetup => $subject === null && PasswordHelp::serves($member),
            self::PasswordHelpGive => $subject === null,
            self::EmailChange, self::PasswordChange => $subject === null,
            self::MfaDisable => $subject === null && $member->hasEnabledTwoFactorAuthentication(),
            self::MfaRecoveryCodes => $subject === null && $member->holdsSecondFactor(),
            self::PasskeyRemove => self::canonicalId($subject) !== null && $member->passkeys()->whereKey(self::canonicalId($subject))->exists(),
            self::AiAccountDelete => ($account = self::aiAccount($subject)) !== null && $account->withdrawal_started_at === null
                && Gate::forUser($member)->allows('manageAiAccount', $account),
            // WithdrawalRequest's refusal, asked again before the check so it never issues a grant nothing can spend.
            self::Withdrawal => $subject === null && (int) $member->getKey() !== 1 && ! $member->isAdministrator() && $member->withdrawal_started_at === null,
            self::AiToken => ($account = self::aiAccount($subject)) !== null && Gate::forUser($member)->allows('manageAiAccount', $account),
            // The subject is what the check made, which the binding decides; the drawn version is the binding's to compare.
            self::MfaSetup, self::PasskeyAdd => true,
            // The binding compares the request; the id's own shape is checked here so it can name a URL, which exists only with the screen.
            self::OAuthConsent => PassportKeys::present() && Feature::Mcp->enabled() && is_string($subject) && preg_match('/^[0-9a-f]{40}$/', $subject) === 1,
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
            self::MfaSetup, self::MfaDisable => route('member.config', ['category' => 'mfa']),
            self::MfaRecoveryCodes => route('member.config', ['category' => 'recoveryCodes']),
            self::PasskeyAdd, self::PasskeyRemove => route('member.config', ['category' => 'passkey']),
            self::AiToken, self::AiAccountDelete => route('member.config.ai.show', ['member' => $subject]),
            self::OAuthConsent => route('mcp.oauth.consent.show', ['request' => (string) $subject]),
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
            self::MfaSetup, self::MfaDisable => MemberConfigCategory::Mfa,
            self::MfaRecoveryCodes => MemberConfigCategory::RecoveryCodes,
            self::PasskeyAdd, self::PasskeyRemove => MemberConfigCategory::Passkey,
            self::AiToken, self::AiAccountDelete => MemberConfigCategory::Ai,
            default => null,
        };
    }

    /** The Modern page whose dialog does this check. */
    public function modernUrl(?string $subject = null): string
    {
        return match ($this) {
            self::PasswordHelpSetup, self::PasswordHelpGive => route('member.config.password-help'),
            self::EmailChange => route('member.config.email.edit'),
            self::PasswordChange => route('member.config.password.edit'),
            self::Withdrawal => route('member.config.withdrawal.edit'),
            self::MfaSetup, self::MfaDisable => route('member.config.mfa.edit'),
            self::MfaRecoveryCodes => route('member.config.recovery-codes.edit'),
            self::PasskeyAdd, self::PasskeyRemove => route('member.config.passkeys.edit'),
            self::AiToken, self::AiAccountDelete => route('member.config.ai.show', ['member' => $subject]),
            self::OAuthConsent => route('mcp.oauth.consent.show', ['request' => (string) $subject]),
            default => route('member.config'),
        };
    }

    /**
     * The request a check that runs the operation submits; null for the purposes it does not.
     *
     * @return array{url: string, method: 'post'|'delete'}|null
     */
    public function operation(?string $subject = null): ?array
    {
        return match ($this) {
            self::MfaDisable => ['url' => route('member.config.mfa.disable'), 'method' => 'post'],
            self::MfaRecoveryCodes => ['url' => route('member.config.mfa.recovery'), 'method' => 'post'],
            self::PasskeyRemove => ['url' => route('member.config.passkeys.destroy', ['id' => $subject]), 'method' => 'delete'],
            self::AiAccountDelete => ['url' => route('member.config.ai.destroy', ['member' => $subject]), 'method' => 'post'],
            default => null,
        };
    }

    public function confirmLead(?string $subject = null): string
    {
        return match ($this) {
            self::EmailChange => __('Before you change your email address, we will confirm it is you.'),
            self::PasswordChange => __('Before you change your password, we will confirm it is you.'),
            self::Withdrawal => __('Before you withdraw, we will confirm it is you.'),
            self::MfaSetup => __('Before you set up the authenticator app, we will confirm it is you.'),
            self::PasskeyAdd => __('Before you add a passkey, we will confirm it is you.'),
            self::OAuthConsent => __('Before you connect, we will confirm it is you.'),
            self::AiToken => __('Before you issue an access token for :name, we will confirm it is you.', ['name' => (string) self::aiAccount($subject)?->name]),
            self::MfaDisable => __('You are removing the authenticator app.'),
            self::MfaRecoveryCodes => __('You are creating recovery codes.'),
            self::PasskeyRemove => self::passkeyLead($subject),
            self::AiAccountDelete => __('You are deleting :name. This cannot be undone.', ['name' => (string) self::aiAccount($subject)?->name]),
            default => __('Please confirm it is you.'),
        };
    }

    /**
     * What the check makes or compares for the save, for the purposes whose grant is bound to it rather than to the
     * request's subject; `$token` is the consent screen's, carried with the check.
     */
    public function grantBinding(?string $subject, ?string $token = null): ?GrantBinding
    {
        return match ($this) {
            self::PasskeyAdd => app(PasskeyRegistrationBinding::class),
            self::MfaSetup => new MfaSetupBinding(app(EnableMemberMfa::class), $subject),
            self::OAuthConsent => new ConsentBinding(request()->session(), $subject, $token),
            default => null,
        };
    }

    /** A subject id read only in its canonical form, so one target has one subject. */
    public static function canonicalId(?string $subject): ?int
    {
        return $subject !== null && preg_match('/^[1-9][0-9]{0,18}$/', $subject) === 1 ? (int) $subject : null;
    }

    private static function aiAccount(?string $subject): ?Member
    {
        $id = self::canonicalId($subject);

        return $id === null ? null : Member::find($id);
    }

    private static function passkeyLead(?string $subject): string
    {
        $id = self::canonicalId($subject);
        $passkey = $id === null ? null : Passkey::query()->find($id);
        $name = $passkey !== null && $passkey->name !== '' ? $passkey->name : __('Passkey');
        $last = $passkey === null || ! Passkey::query()->where('user_id', $passkey->user_id)->whereKeyNot($id)->exists();

        return $last
            ? __('You are removing the passkey ":name". You will sign in with your password from now on.', ['name' => $name])
            : __('You are removing the passkey ":name". It will no longer sign you in; your other passkeys and your password still will.', ['name' => $name]);
    }
}
