<?php

namespace App\Providers;

use App\Actions\Fortify\AuthenticateMember;
use App\Actions\Fortify\CreateNewMember;
use App\Actions\Fortify\ResetMemberPassword;
use App\Actions\Fortify\Responses\NeutralPasswordResetLinkResponse;
use App\Actions\Fortify\Responses\RefusedPasswordResetResponse;
use App\Actions\Fortify\Responses\SignedOutResponse;
use App\Auth\ProxySignIn\ProxySignIn;
use App\Auth\RequireSecondLoginProof;
use App\Auth\StorePasskeyAttestation;
use App\Auth\TwoFactorLoginRequest;
use App\Auth\VerifyPasskeyAssertion;
use App\Captcha\Captcha;
use App\Features\Auth\AuthScreen;
use App\Features\Auth\LoginFormData;
use App\Features\Auth\LoginThrottle;
use App\Features\Auth\PasskeyChallenge;
use App\Features\Auth\PasskeyLoginController;
use App\Http\Requests\Auth\PasskeyLoginRequest;
use App\Http\Requests\Auth\SendPasswordResetLinkRequest;
use App\Models\Member;
use App\Rules\NewLoginId;
use App\Services\GadgetService;
use App\Services\SnsSettingService;
use App\Support\Database\IdentifierCollation;
use App\Support\MarkdownText;
use App\Support\SecurityLog;
use App\Support\SiteMail;
use App\Support\SnsSettingKey;
use App\Support\ThrottleAddress;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse;
use Laravel\Fortify\Contracts\LogoutResponse;
use Laravel\Fortify\Contracts\RedirectsIfTwoFactorAuthenticatable;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Requests\SendPasswordResetLinkRequest as FortifySendPasswordResetLinkRequest;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest as FortifyTwoFactorLoginRequest;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Http\Requests\PasskeyVerificationRequest;
use Laravel\Passkeys\Passkeys;

class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Fortify's own routes are never registered: its /user/two-factor-* management routes would
        // bypass this app's re-auth and revocation contract (docs/internals/security.md).
        Fortify::ignoreRoutes();

        // Both outcomes of a forgot-password request resolve to the same neutral response, so the
        // endpoint cannot be used to enumerate which addresses have an account.
        $this->app->singleton(SuccessfulPasswordResetLinkRequestResponse::class, NeutralPasswordResetLinkResponse::class);
        $this->app->singleton(FailedPasswordResetLinkRequestResponse::class, NeutralPasswordResetLinkResponse::class);

        $this->app->singleton(LogoutResponse::class, SignedOutResponse::class);

        // Bound, not a singleton: it is made with the status it answers.
        $this->app->bind(FailedPasswordResetResponse::class, RefusedPasswordResetResponse::class);

        $this->app->bind(PasskeyVerificationRequest::class, PasskeyLoginRequest::class);
        $this->app->bind(VerifyPasskey::class, VerifyPasskeyAssertion::class);
        $this->app->bind(StorePasskey::class, StorePasskeyAttestation::class);
        $this->app->bind(FortifyTwoFactorLoginRequest::class, TwoFactorLoginRequest::class);
        $this->app->bind(FortifySendPasswordResetLinkRequest::class, SendPasswordResetLinkRequest::class);

        $this->app->scoped(RedirectsIfTwoFactorAuthenticatable::class, RequireSecondLoginProof::class);
    }

    public function boot(): void
    {
        Fortify::createUsersUsing(CreateNewMember::class);

        // Memoised per request: with the two-factor feature on, Fortify's login pipeline calls this
        // twice on a successful login, and a failure throws at the first call so it is counted once.
        Fortify::authenticateUsing(function (Request $request): ?Member {
            if ($request->attributes->has('login.member')) {
                return $request->attributes->get('login.member');
            }

            // A soft escalation, never a lockout: a bad solve re-renders the form and is not counted as
            // a login failure.
            if ($this->loginChallengeRequired($request) && ! $this->loginCaptchaSolved($request)) {
                throw ValidationException::withMessages(['altcha' => __('Captcha verification failed. Please try again.')]);
            }

            $member = app(AuthenticateMember::class)($request);

            $throttle = app(LoginThrottle::class);
            $account = (string) $request->input(Fortify::username());
            $member
                ? $throttle->forgiveOwn(ThrottleAddress::of($request), $account)
                : $throttle->recordFailure(ThrottleAddress::of($request), $account);

            $request->attributes->set('login.member', $member);

            return $member;
        });

        Fortify::resetUserPasswordsUsing(ResetMemberPassword::class);

        Fortify::loginView(function (Request $request) {
            if (($refused = ProxySignIn::refusalNotice($request)) !== null) {
                $request->session()->now('error', implode(' ', array_filter([$request->session()->get('error'), $refused])));
            }

            $props = LoginFormData::for($request);
            $gadgets = app(GadgetService::class);

            return AuthScreen::render($request, 'login', 'auth.login',
                // The message is a Modern-only slot; Classic carries the same kind of copy in its
                // login gadgets, so the settings tier is never read on the Classic path.
                function () use ($props) {
                    // Whoever signed in here before, however that ended, leaves the browser's history unreadable.
                    Inertia::clearHistory();

                    return Inertia::render('auth/login', $props + ['loginMessage' => $this->loginMessage()]);
                },
                $props + [
                    'zones' => $gadgets->zones('login', viewer: $request->user()),
                    'layout' => $gadgets->layoutLetter('login'),
                ]);
        });
        // OpenPNE 3's addresses and a bookmark lead here on a site that mails no link.
        Fortify::requestPasswordResetLinkView(fn (Request $request) => ! SiteMail::enabled() ? redirect()->route('password_help') : AuthScreen::render(
            $request, 'password.request', 'auth.forgot-password',
            fn () => Inertia::render('auth/forgot-password', ['loginId' => LoginFormData::for($request)['loginId']]),
            ['loginId' => LoginFormData::for($request)['loginId']],
        ));
        Fortify::resetPasswordView(function (Request $request) {
            $props = ['email' => self::emailOf($request), 'token' => $request->route('token')];

            return AuthScreen::render($request, 'password.reset', 'auth.reset-password',
                fn () => Inertia::render('auth/reset-password', $props), $props);
        });
        Fortify::twoFactorChallengeView(fn (Request $request) => AuthScreen::render(
            $request, 'two-factor.login', 'auth.two-factor-challenge',
            fn () => Inertia::render('auth/two-factor-challenge'),
        ));

        // Auth-flow rate limiters (content/social write limiters live in AppServiceProvider).
        RateLimiter::for('login', function (Request $request) {
            // A solved challenge has a count of its own, so that a member past the first one gets through.
            // Also when the failures have expired since the form asked for it.
            $solved = $request->filled('altcha') && app(Captcha::class)->enabled() && $this->loginCaptchaSolved($request);
            [$perMinute, $prefix] = $solved ? [20, 'solved|'] : [5, ''];

            $username = Str::lower(self::emailOf($request));
            $address = ThrottleAddress::of($request);

            // By what the column takes for one address, not by the member found, which would tell who has
            // an account; and by the letters, since a column in another DB_COLLATION may fold accents too.
            return [
                Limit::perMinute($perMinute)->by($prefix.IdentifierCollation::key(DB::connection(), $username).'|'.$address),
                Limit::perMinute($perMinute)->by($prefix.Str::transliterate($username.'|'.$address)),
            ];
        });

        RateLimiter::for('captcha-challenge', fn (Request $request) => Limit::perMinute(60)->by('captcha-challenge|'.ThrottleAddress::of($request)));

        // Keyed by the challenged member alone, since the adversary already holds the password and an
        // IP component would hand a distributed attacker 5/min per IP; a stray with no login.id shares
        // one bucket and fails at challengedUser() anyway. A recovery code sent alone, too long to guess,
        // counts per session, so nobody else's attempts keep a member from using theirs.
        RateLimiter::for('two-factor', function (Request $request) {
            $key = 'two-factor|'.$request->session()->get('login.id');

            return Limit::perMinute(5)->by($request->filled('recovery_code') && ! $request->filled('code')
                ? $key.'|recovery|'.hash('sha256', $request->session()->getId())
                : $key);
        });

        // Keyed like the two-factor limiter, for the same reason.
        RateLimiter::for('passkey-challenge', function (Request $request) {
            return Limit::perMinute(5)->by('passkey-challenge|'.$request->session()->get(PasskeyChallenge::SLOT.'.member_id'));
        });

        // Keyed by the member, not the IP: the adversary here already holds the session, so the
        // proof-guess budget must not scale with attacker IPs.
        RateLimiter::for('mfa-manage', function (Request $request) {
            return Limit::perMinute(5)->by('mfa-manage|'.($request->user()?->getKey() ?? ThrottleAddress::of($request)));
        });

        // A step-up checks a six-digit code, so every route that asks for one carries a guess budget.
        RateLimiter::for('member-reauth', function (Request $request) {
            return Limit::perMinute(5)->by('member-reauth|'.($request->user()?->getKey() ?? ThrottleAddress::of($request)));
        });

        // The saves that write a credential, apart from the identity check before them, which would
        // otherwise spend the same budget twice for one change.
        RateLimiter::for('member-credential-write', function (Request $request) {
            return Limit::perMinute(5)->by('member-credential-write|'.($request->user()?->getKey() ?? ThrottleAddress::of($request)));
        });

        RateLimiter::for('reauth-passkey', function (Request $request) {
            return Limit::perMinute(10)->by('reauth-passkey|'.($request->user()?->getKey() ?? ThrottleAddress::of($request)));
        });

        RateLimiter::for('passkey-manage', function (Request $request) {
            return Limit::perMinute(5)->by('passkey-manage|'.($request->user()?->getKey() ?? ThrottleAddress::of($request)));
        });

        // An assertion cannot be guessed, so this is abuse hygiene per IP rather than a guess budget.
        RateLimiter::for('passkey-login', function (Request $request) {
            return Limit::perMinute(10)->by('passkey-login|'.ThrottleAddress::of($request));
        });

        // Leaving and coming back count one each, and a whole office may come from one address.
        RateLimiter::for('external-sign-in', fn (Request $request) => Limit::perMinute(200)->by('external-sign-in|'.ThrottleAddress::of($request)));

        // The package logs a verified passkey in directly, without AuthenticateMember's gates
        // (docs/internals/security.md, "Member passkeys").
        Passkeys::authorizeLoginUsing(function (Request $request, Member $member): bool {
            if ($member->is_login_rejected || $member->isAiAccount()) {
                SecurityLog::event('passkey.refused', ['guard' => 'member', 'member_id' => $member->getKey()]);
                $request->attributes->set(PasskeyLoginController::REFUSED_BY_GATE, true);

                return false;
            }

            // A half-finished password login (either challenge pending) must not outlive the session
            // it started in.
            $request->session()->forget(['login.id', TwoFactorLoginRequest::GENERATION, PasskeyChallenge::SLOT, PasskeyChallenge::OPTIONS_SLOT]);

            return true;
        });

        // Keyed by the owning member, not the IP: each call adds or removes a member row, so the
        // budget belongs to whoever spends it.
        RateLimiter::for('ai-manage', function (Request $request) {
            return Limit::perMinute(5)->by('ai-manage|'.($request->user()?->getKey() ?? ThrottleAddress::of($request)));
        });

        // Setting a receiver up takes three, and a slip in its address one more each. Two of them make the site dial out.
        RateLimiter::for('ai-calls', fn (Request $request) => Limit::perMinute(15)->by('ai-calls|'.($request->user()?->getKey() ?? ThrottleAddress::of($request))));

        // Apart from ai-manage, so screens opened in a row leave the answer its budget (docs/internals/mcp.md, "Signing in from a client").
        RateLimiter::for('oauth-authorize', function (Request $request) {
            $member = $request->user('member');

            return $member !== null
                ? Limit::perMinute(20)->by('oauth-authorize|'.$member->getKey())
                : Limit::perMinute(60)->by('oauth-authorize|ip:'.ThrottleAddress::of($request));
        });

        // Two limits, whichever trips first: per-(email,ip) caps re-sends to one address; per-ip caps
        // using the endpoint to mail many *different* addresses (a registration-mail relay) — the
        // per-email key alone gives each address its own bucket, so it cannot bound that.
        RateLimiter::for('register-email', function (Request $request) {
            $email = Str::transliterate(Str::lower(self::emailOf($request)));

            return [
                Limit::perMinute(5)->by($email.'|'.ThrottleAddress::of($request)),
                Limit::perMinute(10)->by('register-ip|'.ThrottleAddress::of($request)),
            ];
        });

        // The site-wide limb bounds the admin-mail relay from many addresses; an attacker who spends it
        // silences real requests for the hour, which a courtesy mail can bear.
        RateLimiter::for('capacity-request', fn (Request $request) => [
            Limit::perMinute(3)->by('capacity-request|'.ThrottleAddress::of($request)),
            Limit::perHour(20)->by('capacity-request|site'),
        ]);

        // Per name as well as per address: a code cannot be guessed, but a login ID can be asked for by anyone.
        RateLimiter::for('password-help', fn (Request $request) => [
            Limit::perMinute(10)->by('password-help|'.ThrottleAddress::of($request)),
            Limit::perHour(20)->by('password-help-name|'.IdentifierCollation::key(DB::connection(), (string) NewLoginId::normalized($request->input('login'))).'|'.ThrottleAddress::of($request)),
        ]);
        RateLimiter::for('password-page', fn (Request $request) => Limit::perMinute(10)->by('password-page|'.ThrottleAddress::of($request)));

        // The 40-char token is the real gate; this bounds blind guessing against it.
        RateLimiter::for('register-complete', fn (Request $request) => Limit::perMinute(10)->by('register-complete|'.ThrottleAddress::of($request)));

        // Member invitation send, keyed by the inviting (authenticated) member, not the IP: per-(member,
        // email) caps re-inviting one address; per-member bounds using the form to mail many different
        // addresses (an invite-mail relay).
        RateLimiter::for('member-invite', function (Request $request) {
            $memberId = $request->user()?->getKey() ?? ThrottleAddress::of($request);
            $email = Str::transliterate(Str::lower(self::emailOf($request)));

            return [
                Limit::perMinute(3)->by('member-invite|'.$memberId.'|'.$email),
                Limit::perMinute(10)->by('member-invite|'.$memberId),
            ];
        });

        // One link serves a whole group, so a member who needs more than this in an hour is not inviting.
        RateLimiter::for('invite-link-create', fn (Request $request) => Limit::perHour(20)->by('invite-link-create|'.($request->user()?->getKey() ?? ThrottleAddress::of($request))));

        // Wide enough for a room of people opening one link from the same address; the token is the real gate.
        RateLimiter::for('invite-link', fn (Request $request) => Limit::perMinute(60)->by('invite-link|'.ThrottleAddress::of($request)));

        // Email-change request, keyed by the authenticated member: bounds repeated change requests and
        // the enumeration surface of the new-address uniqueness check.
        RateLimiter::for('email-change', function (Request $request) {
            $memberId = $request->user()?->getKey() ?? ThrottleAddress::of($request);

            return Limit::perMinute(5)->by('email-change|'.$memberId);
        });

        // Attached to every Fortify route via config, hence the name filter; the broker itself
        // throttles only per email, leaving guessing across addresses open.
        RateLimiter::for('password-reset', function (Request $request) {
            return in_array($request->route()?->getName(), ['password.email', 'password.update'], true)
                ? Limit::perMinute(5)->by('password-reset|'.ThrottleAddress::of($request))
                : Limit::none();
        });
    }

    /**
     * The administrator's login screen message, as the stored Markdown plus its sanitized HTML, or
     * null when unset. Rendering goes through App\Support\MarkdownText — the same allowlist pipeline
     * a member body takes — so the operator's text reaches the client as safe HTML, never raw.
     *
     * @return array{body: string, bodyHtml: string}|null
     */
    private function loginMessage(): ?array
    {
        $body = (string) app(SnsSettingService::class)->get(SnsSettingKey::LoginMessage);

        if (Str::trim($body) === '') {
            return null;
        }

        return ['body' => $body, 'bodyHtml' => MarkdownText::render($body)->toHtml()];
    }

    /** Whether this IP has failed enough logins that the form must now carry a CAPTCHA. */
    private function loginChallengeRequired(Request $request): bool
    {
        return app(Captcha::class)->enabled()
            && app(LoginThrottle::class)->challengeRequired(ThrottleAddress::of($request));
    }

    /**
     * Memoised because the solution is single-use and one request reads it more than once (the rate
     * limiter, then the authentication callback).
     */
    private function loginCaptchaSolved(Request $request): bool
    {
        if (! $request->attributes->has('login.captcha')) {
            $payload = $request->input('altcha');
            $request->attributes->set('login.captcha', app(Captcha::class)->verify(is_string($payload) ? $payload : null));
        }

        return $request->attributes->get('login.captcha');
    }

    /** The address as sent, which these readers see before any validation: a list is no address. */
    private static function emailOf(Request $request): string
    {
        $email = $request->input('email');

        return is_string($email) ? $email : '';
    }
}
