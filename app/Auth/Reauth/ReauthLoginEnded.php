<?php

namespace App\Auth\Reauth;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Rendered after the transaction it was thrown in rolled back, so the sign-out's own writes stand. */
final class ReauthLoginEnded extends AuthenticationException
{
    public function render(Request $request): JsonResponse|RedirectResponse
    {
        return ReauthLogin::relogin($request);
    }
}
