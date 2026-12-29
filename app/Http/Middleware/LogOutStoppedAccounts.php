<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\External\AccountWatch;
use App\Auth\SessionGuard;
use App\Models\Member;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Makes the request a guest's where the account that signed the member in turns out to be stopped at its provider. */
final class LogOutStoppedAccounts
{
    public function __construct(private readonly AccountWatch $watch) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (AccountWatch::providers() !== []) {
            $guard = Auth::guard('member');
            assert($guard instanceof SessionGuard);
            $member = $guard->user();
            if ($member instanceof Member && $this->watch->ask($member, $request->session())) {
                // Read again, the login is found ended.
                $guard->forgetUser();
            }
        }

        return $next($request);
    }

    public function terminate(): void
    {
        rescue(fn () => $this->watch->sweep());
    }
}
