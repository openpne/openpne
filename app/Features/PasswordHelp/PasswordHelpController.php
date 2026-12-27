<?php

declare(strict_types=1);

namespace App\Features\PasswordHelp;

use App\Actions\Fortify\PasswordValidationRules;
use App\Auth\PasswordAuthority;
use App\Auth\PasswordResetLinkUnusable;
use App\Compat\RouteParityRegistry;
use App\Features\Member\Actions\ChangeMemberPassword;
use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Models\PasswordPage;
use App\Notifications\Member\PasswordChangedNotification;
use App\Support\SecurityLog;
use App\Support\SiteLocale;
use App\Support\SiteMail;
use App\Support\SurfaceResolver;
use App\Support\UserAgentLabel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response;

/** The signed-out side: someone no mail reaches who cannot sign in. */
class PasswordHelpController extends Controller
{
    use PasswordValidationRules;

    public function __construct(private readonly ChangeMemberPassword $change) {}

    public function start(Request $request): View|Response|RedirectResponse
    {
        if (Auth::check()) {
            return $this->signedIn();
        }

        return $this->screen($request, 'auth.password-help', 'auth/password-help', ['mail' => SiteMail::enabled()]);
    }

    public function useCode(Request $request): RedirectResponse
    {
        if (Auth::check()) {
            return $this->signedIn();
        }

        $input = $request->validate(['login' => ['required', 'string', 'max:255'], 'code' => ['required', 'string', 'max:64']]);
        $member = PasswordHelp::find($input['login']);
        $authority = new CodeAuthority($input['code']);
        // One answer for a name nobody has and a code that is not theirs.
        $wrong = ValidationException::withMessages(['code' => __('The login ID and the code do not match.')])->redirectTo(route('password_help'));
        if ($member === null || ! $authority->matches($member)) {
            SecurityLog::event('password.code_refused', ['member_id' => $member?->getKey()]);
            throw $wrong;
        }

        try {
            $this->write($request, $member, $authority, 'code');
        } catch (PasswordResetLinkUnusable) {
            throw $wrong;
        } catch (ValidationException $e) {
            throw $e->redirectTo(route('password_help'));
        }
        PasswordHelp::showNext((string) $authority->newCode);

        return redirect()->route('password_help.done');
    }

    public function show(Request $request, string $token): View|Response|RedirectResponse
    {
        if (Auth::check()) {
            return $this->signedIn();
        }

        $member = PasswordPage::usable($token)->first()?->member;

        return $this->screen($request, 'auth.password-help-set', 'auth/password-help-set', [
            'token' => $token,
            'usable' => $member !== null,
            // For the password manager.
            'loginName' => $member?->email ?? $member?->login_id,
        ]);
    }

    public function setPassword(Request $request, string $token): RedirectResponse
    {
        if (Auth::check()) {
            return $this->signedIn();
        }

        $page = redirect()->route('password_help.show', ['token' => $token]);
        $member = PasswordPage::usable($token)->first()?->member;
        if ($member === null) {
            return $page;
        }

        try {
            $this->write($request, $member, new PageAuthority($token), 'cli');
        } catch (PasswordResetLinkUnusable) {
            return $page;
        } catch (ValidationException $e) {
            throw $e->redirectTo($page->getTargetUrl());
        }

        return redirect()->route('login')->with('status', __('Your password has been changed. Please sign in with the new one.'));
    }

    public function done(Request $request): View|Response|RedirectResponse
    {
        if (Auth::check()) {
            return $this->signedIn();
        }

        return $this->screen($request, 'auth.password-help-done', 'auth/password-help-done');
    }

    /** Told rather than sent home in silence: the one signed in here may be somebody else. */
    private function signedIn(): RedirectResponse
    {
        return redirect()->route('home')->with('status', __('You are logged in. To set a new password for a forgotten one, log out first and open the page again.'));
    }

    /** @throws ValidationException|PasswordResetLinkUnusable */
    private function write(Request $request, Member $member, PasswordAuthority $authority, string $via): void
    {
        Validator::make(['name' => $member->name, 'login_id' => $member->login_id, 'email' => $member->email] + $request->only('password', 'password_confirmation'), [
            'password' => $this->passwordRules(),
        ])->validate();
        ($this->change)($member, (string) $request->input('password'), $authority);
        SecurityLog::event('password.reset', ['member_id' => (int) $member->getKey(), 'via' => $via]);

        // Whoever did it holds the password by now, and the member may be another.
        rescue(fn () => $member->notify((new PasswordChangedNotification(
            $member->locale ?? SiteLocale::default(), now()->getTimestamp(), UserAgentLabel::for($request->userAgent()),
        ))->sentTo($member->email)));
    }

    /** @param  array<string, mixed>  $data */
    private function screen(Request $request, string $classic, string $modern, array $data = []): View|Response
    {
        if (SurfaceResolver::resolve($request, 'auth') === SurfaceResolver::CLASSIC) {
            return view($classic, $data)
                ->with('pageId', RouteParityRegistry::bodyId((string) $request->route()?->getName()))
                ->with('pageClass', 'insecure_page');
        }

        return Inertia::render($modern, $data);
    }
}
