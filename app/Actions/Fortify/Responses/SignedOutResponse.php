<?php

declare(strict_types=1);

namespace App\Actions\Fortify\Responses;

use App\Auth\ProxySignIn\ProxySignIn;
use Inertia\Inertia;
use Laravel\Fortify\Http\Responses\LogoutResponse;

/** Fortify's own, except behind an access proxy, whose sign-out has to follow. */
final class SignedOutResponse extends LogoutResponse
{
    public function toResponse($request)
    {
        $url = $request->wantsJson() ? null : ProxySignIn::logoutUrl($request);

        return $url === null ? parent::toResponse($request) : Inertia::location($url);
    }
}
