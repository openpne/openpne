<?php

declare(strict_types=1);

namespace App\Support;

use App\Auth\ProxySignIn\ProxySignIn;
use App\Auth\SessionGuard;
use App\Features\Member\Actions\WithdrawalStarted;
use App\Http\Middleware\StartSession;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/**
 * The bounce a guest gets from a page that needs a login: OpenPNE 3's notice plus the
 * intended-URL capture. The `auth` middleware produces it through the framework
 * (bootstrap/app.php `redirectGuestsTo`); a page that decides the gate itself — a web-public
 * screen a guest is not entitled to this time — produces it here, so both read the same.
 */
final class GuestLoginRedirect
{
    public static function response(): RedirectResponse
    {
        return redirect()->guest(self::target());
    }

    /** The login URL, after flashing the notice that goes with the bounce. */
    public static function target(): string
    {
        /** @var SessionGuard $guard */
        $guard = Auth::guard('member');

        // A second press of the withdrawal button: the first signed this device out when it started.
        if (request()->routeIs('member.config.withdrawal') && session($guard->withdrawalStartedKey()) === true) {
            // Under a new id, since the first press ends the old one when its purge is done; the token and the old
            // session stay, so a third press is answered the same.
            session()->migrate();
            session()->flash('status', WithdrawalStarted::notice());

            return route('login');
        }

        // Behind an access proxy the login page signs the member in and goes on, or says why it cannot.
        if (ProxySignIn::address(request()) !== null) {
            // Their login had run out, and the login page would begin another for whoever sits here next.
            if (request()->routeIs('logout') && ($url = ProxySignIn::logoutUrl(request())) !== null) {
                throw new HttpResponseException(Inertia::location($url));
            }
            if (! request()->isMethodSafe() && ! request()->expectsJson()) {
                session()->flash('error', __('Your login had ended, so what you sent was not saved. Please send it again.'));
            }

            return route('login');
        }

        // A picture or a fragment on a page this guest may read is no page they asked for, and the notice would wait for the next one.
        if (! StartSession::isBesideThePage(request())) {
            session()->flash('status', __('Please login to visit this page'));
        }

        return route('login');
    }
}
