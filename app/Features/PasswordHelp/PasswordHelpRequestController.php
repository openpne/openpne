<?php

declare(strict_types=1);

namespace App\Features\PasswordHelp;

use App\Auth\PasswordResetLinkUnusable;
use App\Features\Member\Actions\ChangeMemberPassword;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Inertia\Response;

/** The page someone waits on while their helper enters the digits it shows. */
class PasswordHelpRequestController extends Controller
{
    use SetsForgottenPassword;

    public function __construct(private readonly ChangeMemberPassword $change) {}

    public function ask(Request $request): RedirectResponse
    {
        if (Auth::check()) {
            return $this->signedIn();
        }
        $input = $request->validate(['login' => ['required', 'string', 'max:255']]);

        return redirect()->route('password_help.asked', ['token' => PasswordHelpers::ask(PasswordHelp::find($input['login']))]);
    }

    public function show(Request $request, string $token): View|Response|RedirectResponse
    {
        if (Auth::check()) {
            return $this->signedIn();
        }
        $asked = PasswordHelpers::find($token);
        $state = $asked?->state() ?? PasswordHelpers::stateOfNobody($token);
        // Said before the password is typed, as the save would refuse it.
        if (in_array($state, ['waiting', 'ready'], true) && ($asked?->helper_id === null || ! PasswordHelpers::helps($asked->helper_id, $asked->member))) {
            $state = 'stopped';
        }

        return $this->screen($request, 'auth.password-help-asked', 'auth/password-help-asked', [
            'state' => $state,
            'digits' => $state === 'asking' ? PasswordHelpers::digits($token) : null,
            'usableAt' => $state === 'waiting' ? $asked?->usable_at?->toIso8601String() : null,
            // For the password manager, once a helper has vouched for whoever reads this.
            'loginName' => $state === 'ready' ? $asked?->member->email ?? $asked?->member->login_id : null,
            'action' => route('password_help.asked.set', ['token' => $token]),
        ]);
    }

    public function setPassword(Request $request, string $token): RedirectResponse
    {
        if (Auth::check()) {
            return $this->signedIn();
        }
        $page = redirect()->route('password_help.asked', ['token' => $token]);
        $asked = PasswordHelpers::find($token);
        if ($asked === null || $asked->state() !== 'ready') {
            return $page;
        }

        try {
            $this->write($request, $asked->member, new RequestAuthority($asked->id), 'helper');
        } catch (PasswordResetLinkUnusable) {
            return $page;
        } catch (ValidationException $e) {
            throw $e->redirectTo($page->getTargetUrl());
        }

        return redirect()->route('login')->with('status', __('Your password has been changed. Please sign in with the new one.'));
    }
}
