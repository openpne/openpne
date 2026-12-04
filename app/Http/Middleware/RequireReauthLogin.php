<?php

namespace App\Http\Middleware;

use App\Auth\Reauth\ReauthLogin;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Ahead of the form request, so a login without an identifier ends before its password is checked. */
class RequireReauthLogin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (ReauthLogin::identifier($request->session()) === null) {
            return ReauthLogin::relogin($request);
        }

        return $next($request);
    }
}
