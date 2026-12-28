<?php

namespace App\Features\Auth;

use App\Auth\ProxySignIn\ProxySignIn;
use App\Captcha\Captcha;
use App\Compat\RouteParityRegistry;
use App\Features\Auth\Actions\CompleteRegistration;
use App\Features\Auth\Actions\IssueRegistrationToken;
use App\Features\Auth\Actions\IssueResult;
use App\Features\PasswordHelp\PasswordHelp;
use App\Features\Profile\AdministratorEdits;
use App\Features\Profile\Queries\RegistrationFields;
use App\Features\Profile\Serializers\ProfileFormSerializer;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterEmailRequest;
use App\Models\AdminRoleInvite;
use App\Models\InviteLink;
use App\Models\Member;
use App\Models\Profile;
use App\Models\RegistrationToken;
use App\Notifications\Auth\MemberCapacityRequestNotification;
use App\Notifications\Member\AdministratorNoticeNotification;
use App\Rules\NewEmailAddress;
use App\Support\ShellInsertions;
use App\Support\SiteLocale;
use App\Support\SiteMail;
use App\Support\SurfaceResolver;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class RegistrationController extends Controller
{
    private const string SENT_TO = 'registration.sent_to';

    private const string VOUCHED_LINK = 'registration.vouched_link';

    public function __construct(private readonly MemberCapacity $capacity) {}

    public function requestForm(Request $request, SpamTrap $trap, Captcha $captcha, IssueRegistrationToken $issue): View|InertiaResponse|RedirectResponse
    {
        $address = ProxySignIn::address($request);
        if ($address !== null && NewEmailAddress::accepts($address) && Auth::guest()) {
            return $this->vouchedForm($request, $address, $issue);
        }

        return $this->emailForm($request, $trap, $captcha, route('register.request'), ExternalRegistration::shown($request, route('register'))['providers']);
    }

    /** An access proxy has shown whose address it is, which is all a mailed link would show. */
    private function vouchedForm(Request $request, string $address, IssueRegistrationToken $issue): View|InertiaResponse|RedirectResponse
    {
        // A second visit goes on with the first one's link, so a form open in another tab still works.
        $link = $request->session()->get(self::VOUCHED_LINK);
        if (is_string($link) && $this->pending(Str::afterLast($link, '/'))?->email === $address) {
            return redirect()->to($link);
        }

        $issued = $issue->unmailedToken($address, RegistrationTokenSource::Selfservice);
        if ($issued === IssueResult::CapacityFull) {
            return $this->paused($request);
        }
        if ($issued instanceof IssueResult) {
            return redirect()->route('login');
        }

        $link = route('register.form', ['token' => $issued]);
        $request->session()->put(self::VOUCHED_LINK, $link);

        return redirect()->to($link);
    }

    /** @param  list<array{name: string, url: string}>  $providers */
    private function emailForm(Request $request, SpamTrap $trap, Captcha $captcha, string $action, array $providers): View|InertiaResponse
    {
        if ($this->capacity->isFull()) {
            return $this->paused($request);
        }

        $trap->arm($request);

        // Render the widget iff the resolved driver actually enforces a challenge, so the UI can never
        // show a captcha the server is ignoring (e.g. enabled but a non-altcha driver → NullCaptcha).
        return $this->screen($request, 'auth.register-email', 'auth/register-email', [
            'action' => $action,
            'providers' => $providers,
            'honeypot' => SpamTrap::HONEYPOT,
            'captcha' => $captcha->enabled(),
            'challengeUrl' => route('altcha.challenge'),
        ]);
    }

    public function request(RegisterEmailRequest $request, IssueRegistrationToken $issue, SpamTrap $trap): RedirectResponse
    {
        if ($this->capacity->isFull()) {
            return redirect()->route('register');
        }

        // A tripped bot filter only skips issuing the token: the same neutral screen answers either
        // way, so a bot cannot tell it was caught.
        if ($trap->passes($request) && $issue($request->validated()['email']) === IssueResult::CapacityFull) {
            return redirect()->route('register');
        }

        return redirect()->route('register.sent')->with(self::SENT_TO, $request->validated()['email']);
    }

    /** The invite link itself. Whose link it is stays unsaid: whoever finds it posted somewhere can open it. */
    public function inviteForm(Request $request, string $token, SpamTrap $trap, Captcha $captcha): View|InertiaResponse|RedirectResponse
    {
        if (Auth::check()) {
            return redirect()->route('home')->with('status', __('You are already a member. Send this link to the person you want to invite.'));
        }

        $link = $this->openInviteLink($token);
        if ($link === null) {
            return $this->expired();
        }

        if ($link->without_email) {
            return $this->capacity->isFull() ? $this->paused($request) : JoinWithoutEmailController::form($request, $link, $captcha);
        }

        return $this->emailForm($request, $trap, $captcha, route('invite_link.request', ['token' => $token]),
            ExternalRegistration::shown($request, route('invite_link.show', ['token' => $token]), ExternalRegistration::BY_INVITE, $token)['providers']);
    }

    /** As request(), bot filter and neutral answer included, for the one the link lets in. */
    public function inviteRequest(RegisterEmailRequest $request, string $token, IssueRegistrationToken $issue, SpamTrap $trap): RedirectResponse
    {
        $link = $this->openInviteLink($token);
        if ($link === null || $link->without_email) {
            return $this->expired();
        }

        $form = redirect()->route('invite_link.show', ['token' => $token]);
        if ($this->capacity->isFull()) {
            return $form;
        }

        try {
            if ($trap->passes($request) && $issue($request->validated()['email'], RegistrationTokenSource::InviteLink, $link->member, link: $link) === IssueResult::CapacityFull) {
                return $form;
            }
        } catch (RegistrationLinkUnusable) {
            return $this->expired(); // stopped since it was read above
        }

        return redirect()->route('invite_link.sent')->with(self::SENT_TO, $request->validated()['email']);
    }

    private function openInviteLink(string $token): ?InviteLink
    {
        // A mode closed to members' invitations stops both kinds at their ends.
        $link = InviteLink::open()->where('token', $token)->with('member')->first();

        return $link !== null && RegistrationMode::current()->allowsInviteLinkOf($link->member) ? $link : null;
    }

    /**
     * 404 outside a full site, and on a closed one, where the operator has nothing to reopen and
     * the mail would only be a relay.
     */
    public function capacityRequest(Request $request): RedirectResponse
    {
        abort_unless($this->capacity->isFull() && RegistrationMode::current() !== RegistrationMode::Closed, 404);

        if (SiteMail::enabled()) {
            Notification::route('mail', sns_admin_mail_address())->notify(
                new MemberCapacityRequestNotification((string) parse_url((string) config('app.url'), PHP_URL_HOST), SiteLocale::default()),
            );
        } else {
            AdministratorNoticeNotification::seatsRequested();
        }

        return redirect()->route(Auth::check() ? 'home' : 'login')
            ->with('status', __('Your request has been sent to the administrator.'));
    }

    public function sent(Request $request): View|InertiaResponse
    {
        return $this->screen($request, 'auth.register-sent', 'auth/register-sent', ['email' => $request->session()->get(self::SENT_TO)]);
    }

    public function form(Request $request, string $token, RegistrationFields $fields): View|InertiaResponse|RedirectResponse
    {
        $pending = $this->resolveForCompletion($token);
        if ($pending instanceof RedirectResponse) {
            return $pending;
        }

        if ($this->capacity->isFullForCompletion()) {
            return $this->paused($request);
        }

        $lang = $this->translationLang();
        $list = $fields();
        $external = ExternalRegistration::shown($request, route('register.form', ['token' => $token]), ExternalRegistration::BY_LINK, $token);

        if (SurfaceResolver::resolve($request, 'auth') === SurfaceResolver::CLASSIC) {
            return view('auth.register-complete', ['token' => $token, 'email' => $pending->email, 'loginId' => $pending->namesLoginId(), 'external' => $external, 'fields' => $list, 'lang' => $lang])
                ->with('pageId', RouteParityRegistry::bodyId('register.form'))
                ->with('pageClass', 'insecure_page');
        }

        return Inertia::render('auth/register-complete', [
            'token' => $token,
            'email' => $pending->email,
            'loginId' => $pending->namesLoginId(),
            'external' => $external,
            'fields' => ProfileFormSerializer::fields($list, $lang),
            'administratorsEdit' => AdministratorEdits::allowed(),
        ]);
    }

    public function register(Request $request, string $token, CompleteRegistration $complete): RedirectResponse
    {
        $pending = $this->resolveForCompletion($token);
        if ($pending instanceof RedirectResponse) {
            return $pending;
        }

        // The address may have been claimed since issuance, and the form has no email field to show a
        // unique failure on, so each layer that catches it consumes the dead token and redirects to
        // sign in.
        if ($pending->claimed()) {
            return $this->addressClaimed($pending);
        }

        $account = ExternalRegistration::posted($request, route('register.form', ['token' => $token]));
        try {
            $member = $complete($pending, $request->all(), $account);
        } catch (ExternalAccountTaken) {
            return self::accountTaken();
        } catch (MemberCapacityReached) {
            return redirect()->route('register.form', ['token' => $token]);
        } catch (RegistrationLinkUnusable $e) {
            abort_if($e->refused || RegistrationMode::current() === RegistrationMode::Closed, 404);

            return $this->expired();
        } catch (ValidationException $e) {
            if ($e->validator->errors()->hasAny(['email', 'login_id'])) {
                return $this->addressClaimed($pending);
            }

            // name / password / profile errors → back to the form, token kept; named here because the session does not record its URL
            throw $e->redirectTo(route('register.form', ['token' => $token]));
        } catch (QueryException $e) {
            // Only the unique address is a reason to burn the token; any other failure rolled the member
            // back and leaves the link usable for a retry.
            if ($pending->claimed()) {
                return $this->addressClaimed($pending);
            }

            throw $e;
        }

        return self::enter($request, $member, byAccount: $account !== null);
    }

    /** Signs the new member in and leads them on. */
    public static function enter(Request $request, Member $member, bool $byAccount): RedirectResponse
    {
        // Before the login, which then opens the panel's entry too (docs/internals/administrators.md, "The panel's entry").
        if ($member->isAdministrator()) {
            redirect()->setIntendedUrl(url('/admin'));
        }

        ExternalSignInController::login($request, $member, byAccount: $byAccount);
        $request->session()->regenerate();
        ExternalRegistration::forget($request->session());

        // No mail will ever bring them a new password, so the code comes first, administrator or not.
        if (PasswordHelp::unprepared($member)) {
            $request->session()->forget('url.intended');
            PasswordHelp::showNext(PasswordHelp::makeCode($member));

            return redirect()->to(PasswordHelp::settingsUrl(joined: true));
        }

        if ($member->isAdministrator()) {
            $request->session()->forget('url.intended');

            return redirect()->to(url('/admin'));
        }

        return redirect()->intended(route('home'))->with('status', __('Your account is ready.'));
    }

    /**
     * The live token is checked against its own origin, so an admin invite completes even in admin_only
     * mode while a self or member link does not. Closed answers every token it refuses, known, unknown
     * or expired, with the same 404, so the route tells nothing while it is off.
     */
    private function resolveForCompletion(string $token): RegistrationToken|RedirectResponse
    {
        $closed = RegistrationMode::current() === RegistrationMode::Closed;

        // Expired rather than the claimed-address answer, whose "already registered" would be untrue for such a row.
        $pending = $this->pending($token);
        if ($pending === null || ! (NewEmailAddress::accepts($pending->email) || $pending->namesLoginId())) {
            abort_if($closed, 404);

            return $this->expired();
        }

        $inviteLive = AdminRoleInvite::liveFor($pending->email);
        if ($inviteLive) {
            ShellInsertions::withhold();
        }

        abort_unless(RegistrationMode::current()->allows($pending->source, $inviteLive), 404);

        if ($pending->source === RegistrationTokenSource::InviteLink && ! InviteLink::whereKey($pending->invite_link_id)->admitting()->exists()) {
            return $this->expired();
        }

        return $pending;
    }

    /** The live pending registration for a raw token, or null when it is unknown or past its TTL. */
    private function pending(string $rawToken): ?RegistrationToken
    {
        // Exact lookup on the stored hash via the unique index — never a prefix/LIKE match, so a
        // partial token cannot probe the space.
        $row = RegistrationToken::where('token', hash('sha256', $rawToken))->first();
        if ($row === null) {
            return null;
        }

        return $row->isLive() ? $row : null;
    }

    public function legacyLink(): RedirectResponse
    {
        abort_if(RegistrationMode::current() === RegistrationMode::Closed, 404);

        return $this->expired();
    }

    private function expired(): RedirectResponse
    {
        // A null lookup cannot tell a spent token from an expired or unknown one, so the message covers
        // both, and only open mode can offer the self-service entry as the way to a fresh link.
        if (RegistrationMode::current()->allowsOpenRegistration()) {
            return redirect()->route('register')
                ->with('status', __('This registration link is no longer valid. If you have already registered, please sign in; otherwise, enter your email again to get a new link.'));
        }

        return redirect()->route('login')
            ->with('status', __('This registration link is no longer valid. If you have already registered, please sign in; otherwise, ask to be invited again.'));
    }

    /** The token's address now belongs to a member: burn the dead token and send them to sign in. */
    private function addressClaimed(RegistrationToken $pending): RedirectResponse
    {
        $pending->delete();

        return redirect()->route('login')
            ->with('status', $pending->namesLoginId() ? __('This login ID is already in use.') : __('This address is already registered. Please sign in.'));
    }

    public static function accountTaken(): RedirectResponse
    {
        return redirect()->route('login')->with('error', __('A member has this account already. Sign in with it here.'));
    }

    /** The registration-paused screen with the request button. */
    private function paused(Request $request): View|InertiaResponse
    {
        return $this->screen($request, 'auth.registration-paused', 'auth/registration-paused');
    }

    private function translationLang(): string
    {
        return Profile::translationLang();
    }

    /**
     * Pre-login surface seam: Classic returns the OpenPNE 3 Blade shell with the route-parity body
     * id and the insecure_page class; Modern returns the Inertia page.
     *
     * @param  array<string, mixed>  $data
     */
    private function screen(Request $request, string $classicView, string $modernComponent, array $data = []): View|InertiaResponse
    {
        if (SurfaceResolver::resolve($request, 'auth') === SurfaceResolver::CLASSIC) {
            return view($classicView, $data)
                ->with('pageId', RouteParityRegistry::bodyId($request->route()->getName()))
                ->with('pageClass', 'insecure_page');
        }

        return Inertia::render($modernComponent, $data);
    }
}
