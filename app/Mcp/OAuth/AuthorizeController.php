<?php

declare(strict_types=1);

namespace App\Mcp\OAuth;

use App\Auth\Reauth\ReauthLogin;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Laravel\Passport\Client;
use Laravel\Passport\Contracts\AuthorizationViewResponse;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Passport skips the consent screen for a client the user already holds a live token with; here every
 * connection chooses who it speaks for on a screen that is never skipped.
 */
class AuthorizeController extends AuthorizationController
{
    public function authorize(
        ServerRequestInterface $psrRequest,
        Request $request,
        ResponseInterface $psrResponse,
        AuthorizationViewResponse $viewResponse
    ): Response|AuthorizationViewResponse {
        // A login from before grants names none, so its consent request could not be bound; it signs in again and comes back here.
        if ($request->user('member') !== null && ReauthLogin::identifier($request->session()) === null) {
            $response = ReauthLogin::relogin($request);
            // After relogin invalidated the session, which would have dropped it.
            $request->session()->put('url.intended', $request->fullUrl());

            return $response;
        }

        // With that screen never skipped, `prompt` could only end the session from a link (`login`, which
        // Passport also reads in `0login`) or tell the client whether the visitor is signed in (`none`).
        $request->merge(['prompt' => '']);

        return parent::authorize($psrRequest, $request, $psrResponse, $viewResponse);
    }

    protected function hasGrantedScopes(Authenticatable $user, Client $client, array $scopes): bool
    {
        return false;
    }
}
