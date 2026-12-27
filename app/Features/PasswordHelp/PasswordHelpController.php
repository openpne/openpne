<?php

declare(strict_types=1);

namespace App\Features\PasswordHelp;

use App\Actions\Fortify\PasswordValidationRules;
use App\Auth\PasswordAuthority;
use App\Auth\PasswordResetLinkUnusable;
use App\Features\Member\Actions\ChangeMemberPassword;
use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Support\SecurityLog;
use App\Support\SiteMail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The signed-out side: someone no mail reaches who cannot sign in. */
class PasswordHelpController extends Controller
{
    use PasswordValidationRules;

    public function __construct(private readonly ChangeMemberPassword $change) {}

    public function start(): Response
    {
        return Inertia::render('auth/password-help', ['mail' => SiteMail::enabled()]);
    }

    public function useCode(Request $request): RedirectResponse
    {
        $input = $request->validate(['login' => ['required', 'string', 'max:255'], 'code' => ['required', 'string', 'max:64']]);
        $member = PasswordHelp::find($input['login']);
        $authority = new CodeAuthority($input['code']);
        // One answer for a name nobody has and a code that is not theirs.
        $wrong = ValidationException::withMessages(['code' => __('The login ID and the code do not match.')])->redirectTo(route('password_help', ['way' => 'code']));
        if ($member === null || ! $authority->matches($member)) {
            SecurityLog::event('password.code_refused', ['member_id' => $member?->getKey()]);
            throw $wrong;
        }

        try {
            $this->write($request, $member, $authority);
        } catch (PasswordResetLinkUnusable) {
            throw $wrong;
        } catch (ValidationException $e) {
            throw $e->redirectTo(route('password_help', ['way' => 'code']));
        }
        SecurityLog::event('password.reset', ['member_id' => (int) $member->getKey(), 'via' => 'code']);
        Inertia::flash('passwordCode', $authority->newCode);

        return redirect()->route('password_help.done');
    }

    public function ask(Request $request): RedirectResponse
    {
        $input = $request->validate(['login' => ['required', 'string', 'max:255']]);

        return redirect()->route('password_help.show', ['token' => PasswordHelp::ask(PasswordHelp::find($input['login']))]);
    }

    public function show(string $token): Response|RedirectResponse
    {
        $request = PasswordHelp::request($token);
        if ($request === null) {
            return redirect()->route('password_help');
        }
        $state = $request->state();

        return Inertia::render('auth/password-help-wait', [
            'token' => $token,
            'state' => $state,
            'digits' => $state === 'asking' ? $request->digits : null,
            'usableAt' => $state === 'waiting' ? $request->usable_at?->toIso8601String() : null,
            // For the password manager, and only once it has been vouched for.
            'loginId' => $state === 'ready' ? $request->member?->login_id ?? $request->member?->email : null,
        ]);
    }

    public function setPassword(Request $request, string $token): RedirectResponse
    {
        $page = redirect()->route('password_help.show', ['token' => $token]);
        $asked = PasswordHelp::request($token);
        $member = $asked?->member;
        if ($asked === null || $member === null || $asked->state() !== 'ready') {
            return $page;
        }

        try {
            $this->write($request, $member, new RequestAuthority($asked->id));
        } catch (PasswordResetLinkUnusable) {
            return $page;
        } catch (ValidationException $e) {
            throw $e->redirectTo($page->getTargetUrl());
        }
        SecurityLog::event('password.reset', ['member_id' => (int) $member->getKey(), 'via' => $asked->by_operator ? 'cli' : 'helper', 'actor' => $asked->helper_id]);

        return redirect()->route('login')->with('status', __('Your password has been changed. Please sign in with the new one.'));
    }

    public function done(): Response
    {
        return Inertia::render('auth/password-help-done');
    }

    /** @throws ValidationException|PasswordResetLinkUnusable */
    private function write(Request $request, Member $member, PasswordAuthority $authority): void
    {
        Validator::make(['name' => $member->name, 'login_id' => $member->login_id, 'email' => $member->email] + $request->only('password', 'password_confirmation'), [
            'password' => $this->passwordRules(),
        ])->validate();
        ($this->change)($member, (string) $request->input('password'), $authority);
    }
}
