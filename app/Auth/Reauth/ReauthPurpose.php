<?php

namespace App\Auth\Reauth;

use App\Auth\AdminEntry;
use App\Auth\External\ExternalSignInOnly;
use App\Auth\External\Provider;
use App\Auth\PassportKeys;
use App\Auth\WaysIn;
use App\Features\Member\Actions\EnableMemberMfa;
use App\Features\Member\ExternalAccounts;
use App\Features\Member\MemberConfigCategory;
use App\Features\PasswordHelp\PasswordHelp;
use App\Features\PasswordHelp\PasswordHelpers;
use App\Models\ExternalAccount;
use App\Models\Member;
use App\Models\PasswordHelper;
use App\Models\PasswordHelpRequest;
use App\Models\Vendor\Passkey;
use App\Support\Feature;
use App\Support\LocalizedDate;
use App\Support\SiteMail;
use Illuminate\Support\Facades\Auth;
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
    case PasswordCode = 'password-code';
    case PasswordHelperAdd = 'password-helper-add';
    case PasswordHelperRemove = 'password-helper-remove';
    case PasswordHelpGive = 'password-help-give';
    case ExternalAccountConnect = 'external-account-connect';
    case ExternalAccountDisconnect = 'external-account-disconnect';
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
            self::Withdrawal, self::AiToken, self::OAuthConsent => 300,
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
        return in_array($this, [self::MfaDisable, self::MfaRecoveryCodes, self::PasskeyRemove, self::AiAccountDelete, self::PasswordCode, self::PasswordHelperAdd, self::PasswordHelperRemove, self::PasswordHelpGive, self::ExternalAccountConnect, self::ExternalAccountDisconnect], true);
    }

    /** True where a proof is bound to one target, which a proof for another never stands in for. */
    public function takesSubject(): bool
    {
        return in_array($this, [self::PasskeyRemove, self::AiAccountDelete, self::AiToken, self::PasswordHelperAdd, self::PasswordHelperRemove, self::PasswordHelpGive, self::ExternalAccountConnect, self::ExternalAccountDisconnect], true);
    }

    /**
     * Passed where a check is offered, a grant issued and claimed, and a passkey ceremony begun, so a
     * check never outlives the purpose's own gate.
     */
    public function admits(Member $member, ?string $subject): bool
    {
        if ($this->waitsForHold() && PasswordHelpers::hold($member) !== null) {
            return false;
        }

        if ($this->takesLastWayIn($member, $subject)) {
            return false;
        }

        return match ($this) {
            self::PasswordCode => $subject === null && PasswordHelp::offeredTo($member),
            self::PasswordHelperAdd => ($id = self::canonicalId($subject)) !== null && PasswordHelpers::mayHave($member) && ! ExternalSignInOnly::inForce() && Feature::Friend->enabled() && $member->friendships()->whereNull('owner_member_id')->whereKey($id)->exists(),
            self::PasswordHelperRemove => ($id = self::canonicalId($subject)) !== null && PasswordHelper::of((int) $member->getKey(), $id)->exists(),
            self::PasswordHelpGive => ! ExternalSignInOnly::inForce() && ($given = self::helpGiven($subject)) !== null && ($asker = Member::find($given[0])) !== null && PasswordHelpers::helps((int) $member->getKey(), $asker),
            // Only a mailed link confirms an address.
            self::EmailChange => $subject === null && SiteMail::enabled(),
            self::PasswordChange => $subject === null && ! ExternalSignInOnly::inForce(),
            self::MfaDisable => $subject === null && $member->hasEnabledTwoFactorAuthentication(),
            self::MfaRecoveryCodes => $subject === null && $member->holdsSecondFactor(),
            self::PasskeyRemove => self::canonicalId($subject) !== null && $member->passkeys()->whereKey(self::canonicalId($subject))->exists(),
            self::ExternalAccountConnect => ! $member->isAiAccount() && ($provider = Provider::find((string) $subject)) !== null && ! ExternalAccount::of((int) $member->getKey(), $provider)->exists(),
            self::ExternalAccountDisconnect => self::externalAccount($subject)?->member_id === (int) $member->getKey(),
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

    /** Whether it would leave a member without a password with nothing to sign in with. */
    private function takesLastWayIn(Member $member, ?string $subject): bool
    {
        return match ($this) {
            self::PasskeyRemove => WaysIn::isLastPasskey($member, self::canonicalId($subject) ?? 0),
            self::ExternalAccountDisconnect => ($account = self::externalAccount($subject)) !== null && $account->member_id === (int) $member->getKey() && WaysIn::isLastAccount($member, $account),
            default => false,
        };
    }

    /** After a helper's reset, what would make the account the helper's own is refused for a while. */
    public function waitsForHold(): bool
    {
        return in_array($this, [self::MfaSetup, self::PasskeyAdd, self::EmailChange, self::Withdrawal, self::PasswordCode, self::PasswordHelperAdd, self::PasswordHelperRemove, self::PasswordHelpGive, self::ExternalAccountConnect, self::ExternalAccountDisconnect, self::AiAccountDelete], true);
    }

    /** @return list<string> */
    public static function heldValues(): array
    {
        return array_values(array_map(static fn (self $purpose): string => $purpose->value, array_filter(self::cases(), static fn (self $purpose): bool => $purpose->waitsForHold())));
    }

    /** Why admits() refused, for a page that can say it; null where only its absence can be told. */
    public function refusedBecause(Member $member, ?string $subject = null): ?string
    {
        $hold = $this->waitsForHold() ? PasswordHelpers::hold($member) : null;

        return match (true) {
            $hold !== null => __('Your password was set with the help of another member, so this cannot be done until :time.', ['time' => LocalizedDate::dateTime($hold->used_at->addDays(PasswordHelpRequest::HOLD_DAYS))]),
            $this->takesLastWayIn($member, $subject) => WaysIn::whyKept(),
            $this === self::PasswordHelpGive => __('You no longer help with their password.'),
            in_array($this, [self::PasswordHelperAdd, self::PasswordHelperRemove, self::ExternalAccountConnect, self::ExternalAccountDisconnect], true) => __('This has changed meanwhile. Please look at the list again.'),
            default => null,
        };
    }

    /** @return array{int, string}|null the member and the digits a helper typed, as one subject so that a proof serves no other digits */
    public static function helpGiven(?string $subject): ?array
    {
        return $subject !== null && preg_match('/\A([1-9][0-9]{0,18})-([0-9]{6})\z/', $subject, $found) === 1 ? [(int) $found[1], $found[2]] : null;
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
            self::PasswordCode, self::PasswordHelperAdd, self::PasswordHelperRemove, self::PasswordHelpGive => route('member.config', ['category' => 'passwordHelp']),
            self::ExternalAccountConnect, self::ExternalAccountDisconnect => route('member.config', ['category' => 'externalAccounts']),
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
            self::PasswordCode, self::PasswordHelperAdd, self::PasswordHelperRemove, self::PasswordHelpGive => MemberConfigCategory::PasswordHelp,
            self::ExternalAccountConnect, self::ExternalAccountDisconnect => MemberConfigCategory::ExternalAccounts,
            self::AiToken, self::AiAccountDelete => MemberConfigCategory::Ai,
            default => null,
        };
    }

    /** The Modern page whose dialog does this check. */
    public function modernUrl(?string $subject = null): string
    {
        return match ($this) {
            self::PasswordCode, self::PasswordHelperAdd, self::PasswordHelperRemove, self::PasswordHelpGive => route('member.config.password-help'),
            self::ExternalAccountConnect, self::ExternalAccountDisconnect => route('member.config.external-accounts.edit'),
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
            self::PasswordCode => ['url' => route('member.config.password-help.code'), 'method' => 'post'],
            self::PasswordHelperAdd => ['url' => route('member.config.password-help.helper.add', ['subject' => $subject]), 'method' => 'post'],
            self::PasswordHelperRemove => ['url' => route('member.config.password-help.helper.remove', ['subject' => $subject]), 'method' => 'post'],
            self::PasswordHelpGive => ['url' => route('member.config.password-help.give', ['subject' => $subject]), 'method' => 'post'],
            self::ExternalAccountConnect => ['url' => route('member.config.external-accounts.connect', ['subject' => $subject]), 'method' => 'post'],
            self::ExternalAccountDisconnect => ['url' => route('member.config.external-accounts.disconnect', ['subject' => $subject]), 'method' => 'post'],
            self::PasskeyRemove => ['url' => route('member.config.passkeys.destroy', ['id' => $subject]), 'method' => 'delete'],
            self::AiAccountDelete => ['url' => route('member.config.ai.destroy', ['member' => $subject]), 'method' => 'post'],
            default => null,
        };
    }

    public function confirmLead(?string $subject = null): string
    {
        return match ($this) {
            self::EmailChange => __('Before you change your email address, we will confirm it is you.'),
            self::PasswordChange => self::viewerHasPassword() ? __('Before you change your password, we will confirm it is you.') : __('Before you set a password, we will confirm it is you.'),
            self::Withdrawal => __('Before you withdraw, we will confirm it is you.'),
            self::MfaSetup => __('Before you set up the authenticator app, we will confirm it is you.'),
            self::PasskeyAdd => __('Before you add a passkey, we will confirm it is you.'),
            self::OAuthConsent => __('Before you connect, we will confirm it is you.'),
            self::AiToken => __('Before you issue an access token for :name, we will confirm it is you.', ['name' => (string) self::aiAccount($subject)?->name]),
            self::MfaDisable => __('You are removing the authenticator app.'),
            self::MfaRecoveryCodes => __('You are creating recovery codes.'),
            self::PasswordCode => __('You are making a password reset code.'),
            self::PasswordHelperAdd => __('You are asking :name to help if you forget your password.', ['name' => (string) self::personNamed($subject)]),
            self::PasswordHelperRemove => __(':name will no longer help with your password.', ['name' => (string) self::personNamed($subject)]),
            self::PasswordHelpGive => __('You are letting :name set a new password.', ['name' => (string) self::personNamed((string) (self::helpGiven($subject)[0] ?? ''))]),
            self::ExternalAccountConnect => __('You are connecting your :name account. After this check you sign in there.', ['name' => (string) Provider::find((string) $subject)?->name]),
            self::ExternalAccountDisconnect => self::disconnecting(self::externalAccount($subject)),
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

    private static function disconnecting(?ExternalAccount $account): string
    {
        $name = ['name' => $account === null ? '' : ExternalAccounts::nameOf($account)];

        return $account !== null && ExternalAccounts::providerOf($account)?->ownsAddresses === true
            ? __('You are disconnecting your :name account, and your other devices are logged out. An account there with your email address connects itself again when it signs in.', $name)
            : __('You are disconnecting your :name account. It will no longer sign you in, and your other devices are logged out.', $name);
    }

    private static function externalAccount(?string $subject): ?ExternalAccount
    {
        $id = self::canonicalId($subject);

        return $id === null ? null : ExternalAccount::find($id);
    }

    private static function personNamed(?string $subject): ?string
    {
        $id = self::canonicalId($subject);

        return $id === null ? null : Member::find($id)?->name;
    }

    private static function viewerHasPassword(): bool
    {
        $viewer = Auth::guard('member')->user();

        return $viewer instanceof Member && ExternalSignInOnly::asksPasswordOf($viewer);
    }

    private static function passkeyLead(?string $subject): string
    {
        $id = self::canonicalId($subject);
        $passkey = $id === null ? null : Passkey::query()->find($id);
        $name = $passkey !== null && $passkey->name !== '' ? $passkey->name : __('Passkey');
        if (! self::viewerHasPassword()) {
            return __('You are removing the passkey ":name". It will no longer sign you in; your other ways to sign in still will.', ['name' => $name]);
        }
        $last = $passkey === null || ! Passkey::query()->where('user_id', $passkey->user_id)->whereKeyNot($id)->exists();

        return $last
            ? __('You are removing the passkey ":name". You will sign in with your password from now on.', ['name' => $name])
            : __('You are removing the passkey ":name". It will no longer sign you in; your other passkeys and your password still will.', ['name' => $name]);
    }
}
