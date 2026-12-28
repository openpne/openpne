<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\PageMember;
use App\Support\PageOfAnotherMember;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers 409 to a write from a page that was drawn for another member than the one signed in. A tab
 * left open across a sign-out and another member's sign-in still shows the first member's screen, and
 * the browser sends the new session with whatever is pressed there: without this, what is written on
 * that screen is stored as the second member's.
 *
 * Only a mismatch is refused. A request that names nobody is served as before: a page loaded before
 * the site was updated to send the name, a guest's page (the login form), a form a package or an
 * administrator's HTML carries, and any client that is not a page of this site. The name is no
 * credential, and the check is no defence against a forged request, which the CSRF check refuses; it
 * only keeps a member from acting by accident.
 */
class RefusePageOfAnotherMember
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }

        $named = $request->headers->get(PageMember::HEADER) ?? $request->input(PageMember::FIELD);
        // Not a field of any form: an action that stores every input it is sent must not meet it.
        $request->request->remove(PageMember::FIELD);

        $signedIn = PageMember::id();

        // With nobody signed in the request is a guest's, and is answered as one.
        if (is_string($named) && $named !== '' && $signedIn !== null && $named !== (string) $signedIn) {
            throw new PageOfAnotherMember;
        }

        return $next($request);
    }
}
