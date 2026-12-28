<?php

declare(strict_types=1);

namespace App\Features\Auth;

use App\Auth\External\ExternalSignInOnly;
use App\Auth\External\Identity;
use App\Auth\External\Provider;
use App\Features\Auth\Actions\CompleteRegistration;
use App\Features\Auth\Actions\IssueRegistrationToken;
use App\Features\Auth\Actions\IssueResult;
use App\Features\Profile\Data\EditableField;
use App\Features\Profile\Queries\RegistrationFields;
use App\Models\AdminRoleInvite;
use App\Models\ExternalAccount;
use App\Models\InviteLink;
use App\Models\Member;
use App\Models\RegistrationToken;
use App\Rules\NewEmailAddress;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Registering with an account elsewhere in the place of a password (docs/internals/security.md, "Without a password"). Who may
 * register is decided where it is without one: the account only fills in a form that is open to the person.
 */
final class ExternalRegistration
{
    /** Posted by a form drawn with the account, so that one drawn without it still asks for a password. */
    public const string FIELD = 'with_account';

    /** In the address of a form, to have it ask for a password after all. */
    public const string DECLINED = 'password';

    /** Whose token the way to a provider names: a registration link's, or an invite link's. */
    public const string BY_LINK = 'register';

    public const string BY_INVITE = 'invite';

    private const string SLOT = 'registration.external';

    private const int MINUTES = 60;

    public function __construct(private readonly IssueRegistrationToken $issue, private readonly CompleteRegistration $complete, private readonly RegistrationFields $fields) {}

    /** The form the person left for the provider, by the token in its address alone, or null for one who came to sign in. */
    public static function leaving(Request $request): ?string
    {
        $named = static fn (string $name, int $length): ?string => is_string($token = $request->query($name)) && preg_match('/\A[A-Za-z0-9]{'.$length.'}\z/', $token) === 1 ? $token : null;

        return match (true) {
            ($token = $named(self::BY_LINK, 40)) !== null => route('register.form', ['token' => $token]),
            ($token = $named(self::BY_INVITE, 24)) !== null => route('invite_link.show', ['token' => $token]),
            default => null,
        };
    }

    /**
     * Makes whoever signed in a member, where the operator has the provider do that (docs/internals/security.md, "Members by
     * signing in"): at once where the provider told all that the form asks for, else once they filled it in.
     *
     * @return Member|RedirectResponse|null null where the provider does not decide it
     */
    public function enrol(Session $session, Identity $identity): Member|RedirectResponse|null
    {
        $address = $identity->address;
        if (! $identity->registers || $address === null || ! NewEmailAddress::accepts($address) || RegistrationMode::current() === RegistrationMode::Closed) {
            return null;
        }
        if (($open = self::alreadyOpen($session, $address, null)) !== null) {
            self::keep($session, $identity, $open);

            return redirect()->to($open);
        }

        // Built when needed: a message is in the session as soon as it is.
        $full = static fn (): RedirectResponse => redirect()->route('login')->with('error', __('No more members can join now. Please ask the administrator.'));
        $issued = $this->issue->unmailedToken($address, RegistrationTokenSource::Provider);
        if ($issued instanceof IssueResult) {
            return $issued === IssueResult::CapacityFull ? $full() : self::toSignIn($address);
        }

        $form = route('register.form', ['token' => $issued]);
        try {
            // On a site's first day everyone comes at once.
            return retry(3, fn (): Member => ($this->complete)(RegistrationToken::where('token', hash('sha256', $issued))->firstOrFail(), $this->untouchedForm($identity), $identity), 50, static fn (Throwable $e): bool => $e instanceof DeadlockException);
        } catch (ValidationException) {
            self::keep($session, $identity, $form);

            return redirect()->to($form);
        } catch (MemberCapacityReached) {
            return $full();
        } catch (ExternalAccountTaken|RegistrationLinkUnusable|ModelNotFoundException|UniqueConstraintViolationException) {
            // Somebody else was quicker with the address, the account or the link.
            return redirect()->route('login')->with('error', __('This sign-in is no longer valid. Please sign in again.'));
        }
    }

    /** @return array<string, mixed> what the registration form posts when nothing is changed in it */
    private function untouchedForm(Identity $identity): array
    {
        $fields = ($this->fields)()->keyBy(static fn (EditableField $field): int => (int) $field->profile->getKey());

        return [
            'name' => $identity->name,
            'profile' => $fields->map(static fn (EditableField $field): mixed => $field->value === '' ? null : $field->value)->all(),
            'visibility' => $fields->filter(static fn (EditableField $field): bool => (bool) $field->profile->is_edit_public_flag)->map(static fn (EditableField $field): int => $field->visibility->value)->all(),
        ];
    }

    private static function notConnected(Identity $identity): string
    {
        return ExternalSignInOnly::inForce()
            ? __('This :name account is not connected to a member. If you are already a member, do not register again: ask the administrator.', ['name' => $identity->provider->name])
            : __('This :name account is not connected to a member. If you are already a member, do not register again: sign in, then connect it under "External accounts" in the settings.', ['name' => $identity->provider->name]);
    }

    /** Where someone goes on whose account signs no member in; null where nothing here is open to them. */
    public function next(Session $session, Identity $identity, ?string $form): ?RedirectResponse
    {
        $address = $identity->confirmedAddress;
        $isMembers = $address !== null && Member::whereRaw('lower(email) = ?', [$address])->exists();
        $link = null;
        if ($form !== null) {
            $link = InviteLink::open()->where('token', basename($form))->where('without_email', false)->with('member')->first();
            $asksAddress = $form === route('invite_link.show', ['token' => basename($form)]) && $link !== null && RegistrationMode::current()->allowsInviteLinkOf($link->member);
            if (! $asksAddress) {
                // The account would sign in the second member from then on, and no longer the one they are.
                if ($isMembers) {
                    return self::toSignIn($address);
                }
                self::keep($session, $identity, $form);

                return redirect()->to($form);
            }
        } elseif (! RegistrationMode::current()->allowsOpenRegistration()) {
            return null;
        }

        if ($isMembers) {
            return self::toSignIn($address);
        }

        $asked = $form ?? route('register');
        $owned = $identity->address !== null;
        // Its link stays as it is, with who invited them, and they may not go on here.
        if ($address !== null && ! $owned && IssueRegistrationToken::isInvited($address)) {
            return redirect()->to($asked)->with('status', __('You have an invitation to :email already. Open the link in it, and register with :name there.', ['email' => $address, 'name' => $identity->provider->name]));
        }
        $toAddress = static fn (): RedirectResponse => redirect()->to($asked)->with('status', self::notConnected($identity)
            .' '.__('To register, enter your email address first. The page that the mail leads to lets you register with :name.', ['name' => $identity->provider->name]));
        // An administrator's invitation goes to whoever reads the mail of the address now, which a provider that does not own it cannot say.
        if ($address === null || ! NewEmailAddress::accepts($address) || (! $owned && AdminRoleInvite::liveFor($address))) {
            return $toAddress();
        }
        if (($open = self::alreadyOpen($session, $address, $link)) !== null) {
            self::keep($session, $identity, $open);

            return redirect()->to($open);
        }
        try {
            $issued = $this->issue->unmailedToken($address, $link === null ? RegistrationTokenSource::Selfservice : RegistrationTokenSource::InviteLink, $link?->member, $link, toMailbox: ! $owned);
        } catch (RegistrationLinkUnusable) {
            return $link === null ? $toAddress() : redirect()->to($asked);
        }
        if ($issued === IssueResult::CapacityFull) {
            return redirect()->to($asked);
        }
        if ($issued instanceof IssueResult) {
            return self::toSignIn($address);
        }

        $form = route('register.form', ['token' => $issued]);
        self::keep($session, $identity, $form);

        return redirect()->to($form)->with('status', self::notConnected($identity));
    }

    private static function toSignIn(string $address): RedirectResponse
    {
        return redirect()->route('login')->with('error', ExternalSignInOnly::inForce()
            ? __('A member has the address :email already. If that is you, please ask the administrator.', ['email' => $address])
            : __('A member has the address :email already. If that is you, sign in here first, then connect the account under "External accounts" in the settings.', ['email' => $address]));
    }

    /** The form an earlier sign-in opened for the address, which may be under way in another tab. */
    private static function alreadyOpen(Session $session, string $address, ?InviteLink $link): ?string
    {
        $form = $session->get(self::SLOT.'.form');

        return is_string($form) && $form === route('register.form', ['token' => basename($form)])
            && ($open = RegistrationToken::where('token', hash('sha256', basename($form)))->where('email', $address)->where('invite_link_id', $link?->getKey())->live()->first()) !== null
            // The mode may have changed since.
            && RegistrationMode::current()->allows($open->source, AdminRoleInvite::liveFor($address)) ? $form : null;
    }

    private static function keep(Session $session, Identity $identity, string $form): void
    {
        $session->put(self::SLOT, $identity->toKeep() + ['form' => $form, 'at' => now()->getTimestamp()]);
    }

    /** The account the person came back to this form with. */
    public static function held(Session $session, string $form): ?Identity
    {
        $kept = $session->get(self::SLOT);

        return is_array($kept) && ($kept['form'] ?? null) === $form && ($kept['at'] ?? 0) >= now()->subMinutes(self::MINUTES)->getTimestamp() ? Identity::kept($kept) : null;
    }

    public static function forget(Session $session): void
    {
        $session->forget(self::SLOT);
    }

    /**
     * What a form shows: the account, or the providers to choose one of.
     *
     * @return array{account: array{name: string, label: string|null, declineUrl: string}|null, providers: list<array{name: string, url: string}>, nickname: string}
     */
    public static function shown(Request $request, string $form, ?string $kind = null, ?string $token = null): array
    {
        if ($request->query->has(self::DECLINED)) {
            self::forget($request->session());
        }
        $identity = self::held($request->session(), $form);

        return [
            'account' => $identity === null ? null : ['name' => $identity->provider->name, 'label' => $identity->label, 'declineUrl' => $form.'?'.self::DECLINED.'=1'],
            'providers' => $identity !== null ? [] : array_values(array_map(
                static fn (Provider $provider): array => ['name' => $provider->name, 'url' => route('login.with', ['provider' => $provider->key] + ($kind === null ? [] : [$kind => $token]))],
                Provider::all(),
            )),
            'nickname' => $identity->name ?? '',
        ];
    }

    /**
     * What the posted form registers with: the account, or null for a password.
     *
     * @throws ValidationException where the form was drawn with an account that is held no more
     * @throws HttpResponseException the same, or no account, where nothing else registers
     */
    public static function posted(Request $request, string $form): ?Identity
    {
        $held = $request->boolean(self::FIELD) ? self::held($request->session(), $form) : null;
        if ($held === null && ExternalSignInOnly::inForce()) {
            throw new HttpResponseException(redirect()->to($form)->with('error', ExternalSignInOnly::notice()));
        }
        if (! $request->boolean(self::FIELD)) {
            return null;
        }

        return $held
            ?? throw ValidationException::withMessages(['password' => __('Some time has passed since you signed in there. Please sign in there again, or choose a password.')])->redirectTo($form);
    }

    /**
     * In the transaction that made the member, who would else have no way in.
     *
     * @throws ExternalAccountTaken
     */
    public static function connect(Member $member, ?Identity $identity): void
    {
        assert(DB::transactionLevel() > 0);
        if ($identity !== null && ! ExternalAccount::connect((int) $member->getKey(), $identity)) {
            throw new ExternalAccountTaken;
        }
    }
}
