<?php

declare(strict_types=1);

namespace App\Features\PasswordHelp;

use App\Auth\PasswordResetLinkUnusable;
use App\Features\Member\Actions\ChangeMemberPassword;
use App\Http\Controllers\Controller;
use App\Models\PasswordPage;
use App\Support\SecurityLog;
use App\Support\SiteMail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Inertia\Response;

/** The signed-out side: someone no mail reaches who cannot sign in. */
class PasswordHelpController extends Controller
{
    use SetsForgottenPassword;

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
            'action' => route('password_help.set', ['token' => $token]),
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
}
