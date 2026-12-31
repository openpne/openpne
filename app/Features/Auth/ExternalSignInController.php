<?php

declare(strict_types=1);

namespace App\Features\Auth;

use App\Auth\External\Attempt;
use App\Auth\External\ExternalSignInOnly;
use App\Auth\External\Identity;
use App\Auth\External\Provider;
use App\Auth\External\ProviderClient;
use App\Auth\External\SignInFailed;
use App\Auth\Reauth\ReauthLogin;
use App\Auth\Reauth\ReauthReturn;
use App\Auth\TwoFactorLoginRequest;
use App\Auth\VouchedAddress;
use App\Features\Member\Actions\ConfirmWithExternalAccount;
use App\Features\Member\Actions\ConnectExternalAccount;
use App\Features\Member\ExternalAccounts;
use App\Http\Controllers\Controller;
use App\Models\ExternalAccount;
use App\Models\Member;
use App\Support\ReadOnlySite;
use App\Support\SecurityLog;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/** Leaving for an identity provider and coming back (docs/internals/security.md, "Signing in through an identity provider"). */
class ExternalSignInController extends Controller
{
    /** On the request while the provider's word alone signs a member in, which opens no admin panel (StampAdminEntry). */
    public const string SIGNING_IN = 'openpne.external_sign_in.under_way';

    public function __construct(private readonly ProviderClient $client, private readonly ExternalRegistration $registration) {}

    public function start(Request $request, string $provider): RedirectResponse
    {
        $provider = Provider::find($provider) ?? abort(404);
        if (ReadOnlySite::declared()) {
            return $this->toLogin(__('Nothing can be written just now.'));
        }

        $attempt = Attempt::make(ExternalRegistration::leaving($request));
        try {
            $url = $this->client->authorizationUrl($provider, $attempt);
        } catch (SignInFailed $e) {
            return $attempt->registering === null ? $this->toLogin($this->failed($provider, $e)) : redirect()->to($attempt->registering)->with('error', $this->failed($provider, $e));
        }
        $attempt->keep($request->session(), $provider);

        return redirect()->away($url);
    }

    /** What the provider sends back is in the address, so nothing here is drawn: every answer leads on. */
    public function callback(Request $request, string $provider, ConnectExternalAccount $connect, ConfirmWithExternalAccount $confirm): RedirectResponse
    {
        $provider = Provider::find($provider) ?? abort(404);
        $said = static fn (string $name): string => is_string($request->query($name)) ? $request->query($name) : '';
        $attempt = Attempt::take($request->session(), $provider, $said('state'));
        $member = Auth::guard('member')->user();

        if ($attempt === null) {
            // Back, or a reload, once it has done its work.
            return $member instanceof Member ? redirect()->route('home') : $this->toLogin(__('This sign-in is no longer valid. Please sign in again.'));
        }

        $refuse = fn (string $error): RedirectResponse => match (true) {
            $attempt->purpose !== null && $member instanceof Member => ReauthReturn::redirect($request, $member, $attempt->purpose, $attempt->subject, confirmed: false)->with('error', $error),
            $attempt->login !== null => $this->toSettings()->with('error', $error),
            $attempt->registering !== null => redirect()->to($attempt->registering)->with('error', $error),
            default => $this->toLogin($error),
        };
        if ($said('error') === 'access_denied') {
            return $refuse(__('You came back from :name without signing in there.', ['name' => $provider->name]));
        }

        try {
            // Where it says who answers, that has to be the one asked (RFC 9207).
            if ($said('iss') !== '' && rtrim($said('iss'), '/') !== $provider->issuer) {
                throw new SignInFailed('issuer of the answer');
            }
            if ($said('code') === '') {
                throw new SignInFailed('answer: '.($said('error') ?: 'no code'));
            }
            $identity = $this->client->identity($provider, $attempt, $said('code'));
        } catch (SignInFailed $e) {
            return $refuse($this->failed($provider, $e));
        }

        // Some hand it out only when the person agrees to it, Google at the first sign-in alone.
        if ($provider->signsOutStopped && $identity->refreshToken === null && ! $attempt->consenting && $attempt->purpose === null && ExternalAccount::holding($identity)?->getRawOriginal('refresh_token') === null) {
            $again = $attempt->consenting();
            try {
                $url = $this->client->authorizationUrl($provider, $again, $identity);
                $again->keep($request->session(), $provider);

                return redirect()->away($url);
            } catch (SignInFailed $e) {
                return $refuse($this->failed($provider, $e));
            }
        }

        if ($attempt->login === null) {
            return match (true) {
                $member instanceof Member => redirect()->route('home'),
                $attempt->registering === null => $this->signIn($request, $identity),
                ExternalAccount::holding($identity) !== null => $refuse(__('A member has this :name account already. Sign in with it on the login page.', ['name' => $provider->name])),
                default => $this->registration->next($request->session(), $identity, $attempt->registering) ?? $this->toLogin(__('This sign-in is no longer valid. Please sign in again.')),
            };
        }

        if (! $member instanceof Member) {
            return $this->toLogin(__('This sign-in is no longer valid. Please sign in again.'));
        }
        if ($attempt->purpose !== null) {
            try {
                $refused = $confirm($member, $identity, $attempt, $attempt->purpose, $request->session());
            } catch (AuthenticationException) {
                return ReauthLogin::relogin($request);
            }

            return $refused === null ? ReauthReturn::redirect($request, $member, $attempt->purpose, $attempt->subject, confirmed: true) : $refuse($refused);
        }
        try {
            $refused = $connect($member, $identity, (string) $attempt->login, $request->session());
        } catch (AuthenticationException) {
            return $this->toSettings()->with('error', __('Some time has passed, so please confirm it is you again.'));
        }

        return $refused === null
            ? $this->toSettings()->with('status', __('Your :name account is connected. You can sign in with it from now on.', ['name' => $provider->name]))
            : $this->toSettings()->with('error', $refused);
    }

    private function signIn(Request $request, Identity $identity): RedirectResponse
    {
        $provider = $identity->provider;
        $account = ExternalAccount::holding($identity);
        // Looked for again once the member is read: a new password disconnects it, and a login has to be from before or after.
        $member = $account?->member !== null && ExternalAccount::whereKey($account->getKey())->exists() ? $account->member : $this->memberByAddress($identity);
        if ($member instanceof ExternalAccount) {
            return $this->toLogin(ExternalSignInOnly::inForce()
                ? __('You have another :name account connected. Sign in with that one. If you no longer have it, please ask the administrator to disconnect it.', ['name' => $provider->name])
                : __('You have another :name account connected. Sign in with that one, or sign in here and disconnect it in the settings.', ['name' => $provider->name]));
        }
        if ($member === null && ($enrolled = $this->registration->enrol($request->session(), $identity)) !== null) {
            if ($enrolled instanceof RedirectResponse) {
                return $enrolled;
            }
            Inertia::clearHistory();
            ExternalAccount::signedInWith($identity);
            SecurityLog::event('external_sign_in.registered', ['member_id' => $enrolled->getKey(), 'provider' => $provider->key]);

            return RegistrationController::enter($request, $enrolled, byAccount: true);
        }
        if ($member === null) {
            $registering = $this->registration->next($request->session(), $identity, null);
            if ($registering !== null) {
                return $registering;
            }
            SecurityLog::refusal('external_sign_in.unknown', ['provider' => $provider->key]);

            if (ExternalSignInOnly::inForce()) {
                return $this->toLogin(__('This :name account is not connected to a member. Please ask the administrator.', ['name' => $provider->name]));
            }

            return $this->toLogin($provider->ownsAddresses && $identity->address !== null
                ? __('No member has the address :email. If you are already a member, sign in here and change your address to it.', ['email' => $identity->address])
                : __('This :name account is not connected to a member yet. If you are already a member, sign in here first, then connect it under "External accounts" in the settings.', ['name' => $provider->name]));
        }
        if ($member->is_login_rejected || $member->isAiAccount()) {
            SecurityLog::event('external_sign_in.refused', ['member_id' => $member->getKey(), 'provider' => $provider->key]);

            return $this->toLogin(__('You cannot sign in now. Please ask the administrator.'));
        }

        $session = $request->session();
        // Whoever signed in here before leaves the browser's history unreadable.
        Inertia::clearHistory();
        SecurityLog::event('external_sign_in.accepted', ['member_id' => $member->getKey(), 'provider' => $provider->key]);
        ExternalAccount::signedInWith($identity);
        $next = SecondLoginStep::begin($session, $member, $provider->name);
        if ($next !== null) {
            return $next;
        }

        // What a half-finished sign-in by password left.
        $session->forget(['login.id', TwoFactorLoginRequest::GENERATION, PasskeyChallenge::SLOT, PasskeyChallenge::OPTIONS_SLOT]);
        self::login($request, $member, byAccount: true);

        return redirect()->intended(route('home'));
    }

    /** @param  bool  $byAccount  the provider's word alone, and no password */
    public static function login(Request $request, Member $member, bool $byAccount): void
    {
        $request->attributes->set(self::SIGNING_IN, $byAccount);
        Auth::guard('member')->login($member);
        $request->attributes->remove(self::SIGNING_IN);
    }

    /**
     * The account is kept from then on: an address handed to somebody else later comes with another account, and the
     * member who has one of this provider is no longer found by it.
     *
     * @return Member|ExternalAccount|null the other account, where the member with the address has one of this provider
     */
    private function memberByAddress(Identity $identity): Member|ExternalAccount|null
    {
        $member = $identity->address === null ? null : VouchedAddress::member($identity->address);
        if ($member === null || $member->is_login_rejected || $member->isAiAccount()) {
            return $member;
        }
        if (! ExternalAccount::connect((int) $member->getKey(), $identity)) {
            // The same person in another tab, or an account that is not the one the member has.
            return ExternalAccount::holding($identity)?->member ?? ExternalAccount::of((int) $member->getKey(), $identity->provider)->first();
        }
        ExternalAccounts::tellConnected($member, $identity);

        return $member;
    }

    private function failed(Provider $provider, SignInFailed $e): string
    {
        SecurityLog::refusal('external_sign_in.failed', ['provider' => $provider->key, 'reason' => $e->getMessage()]);

        return __('Signing in with :name did not work just now. Please try again in a moment.', ['name' => $provider->name]);
    }

    private function toLogin(string $error): RedirectResponse
    {
        return redirect()->route('login')->with('error', $error);
    }

    private function toSettings(): RedirectResponse
    {
        return redirect()->to(ExternalAccounts::settingsUrl());
    }
}
