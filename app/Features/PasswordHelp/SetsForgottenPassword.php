<?php

declare(strict_types=1);

namespace App\Features\PasswordHelp;

use App\Actions\Fortify\PasswordValidationRules;
use App\Auth\PasswordAuthority;
use App\Auth\PasswordResetLinkUnusable;
use App\Compat\RouteParityRegistry;
use App\Models\Member;
use App\Notifications\Member\PasswordChangedNotification;
use App\Support\SecurityLog;
use App\Support\SiteLocale;
use App\Support\SurfaceResolver;
use App\Support\UserAgentLabel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response;

/** For a controller with a ChangeMemberPassword as $change. */
trait SetsForgottenPassword
{
    use PasswordValidationRules;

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
