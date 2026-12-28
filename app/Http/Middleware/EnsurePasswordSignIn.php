<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\External\ExternalSignInOnly;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Closes what signs a guest in without an identity provider, and all about passwords, on a site that leaves signing in to one. */
final class EnsurePasswordSignIn
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! ExternalSignInOnly::inForce()) {
            return $next($request);
        }
        abort_if($request->expectsJson(), 404);

        return Auth::guard('member')->check()
            ? redirect()->route('member.config')
            : redirect()->route('login')->with('error', ExternalSignInOnly::notice());
    }
}
