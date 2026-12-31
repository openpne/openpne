<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\External\ExternalSignInOnly;
use App\Features\Auth\SecondLoginStep;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Closes what signs a guest in without an identity provider, and all about passwords, on a site that leaves signing in to one. */
final class EnsurePasswordSignIn
{
    /** The second step, where the first may have been a provider's or, begun before the site left signing in to them, a password. */
    public const string SECOND_STEP = self::class.':second-step';

    public function handle(Request $request, Closure $next, string $step = ''): Response
    {
        if (! ExternalSignInOnly::inForce() || ($step === 'second-step' && SecondLoginStep::via($request) !== null)) {
            return $next($request);
        }
        abort_if($request->expectsJson(), 404);

        return Auth::guard('member')->check()
            // A page left open is told why what it sent did nothing.
            ? redirect()->route('member.config')->with($request->isMethodSafe() ? [] : ['error' => ExternalSignInOnly::notice()])
            : redirect()->route('login')->with('error', ExternalSignInOnly::notice());
    }
}
