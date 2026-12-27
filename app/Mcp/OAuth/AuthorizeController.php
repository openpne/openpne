<?php

declare(strict_types=1);

namespace App\Mcp\OAuth;

use App\Http\Middleware\StartSession;
use App\Support\GuestLoginRedirect;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Passport\Client;
use Laravel\Passport\Contracts\AuthorizationViewResponse;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use League\OAuth2\Server\Exception\OAuthServerException;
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
        // Before the login redirect too, which would keep this URL as where to go afterwards.
        abort_unless(self::isOpenedAsPage($request), 403);

        // As the `auth` middleware would, before Passport reads the request: a guest meets no OAuth error and no redirect to a client.
        if (! Auth::guard()->check()) {
            throw new AuthenticationException('Unauthenticated.', [], GuestLoginRedirect::target());
        }

        $query = $psrRequest->getQueryParams();
        if (isset($query['code_challenge']) && ($query['code_challenge_method'] ?? null) !== 'S256') {
            // The metadata offers S256 alone.
            $this->withErrorHandling(fn () => throw OAuthServerException::invalidRequest('code_challenge_method', 'The code challenge method must be S256.'));
        }

        // With that screen never skipped, `prompt` could only end the session from a link (`login`, which
        // Passport also reads in `0login`) or tell the client whether the visitor is signed in (`none`).
        $request->merge(['prompt' => '']);

        return parent::authorize($psrRequest, $request, $psrResponse, $viewResponse);
    }

    private static function isOpenedAsPage(Request $request): bool
    {
        if ($request->headers->has('Sec-Fetch-Dest')) {
            return StartSession::isPageNavigation($request);
        }
        // Over plain HTTP, and in older browsers, only Accept tells: opening a page names text/html, as an Inertia visit does.
        $accept = (string) $request->headers->get('Accept');

        return $accept === '' || str_contains(strtolower($accept), 'text/html');
    }

    protected function hasGrantedScopes(Authenticatable $user, Client $client, array $scopes): bool
    {
        return false;
    }
}
