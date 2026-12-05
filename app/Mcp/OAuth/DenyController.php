<?php

declare(strict_types=1);

namespace App\Mcp\OAuth;

use App\Auth\Reauth\ReauthLogin;
use App\Models\Member;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Http\Controllers\ConvertsPsrResponses;
use Laravel\Passport\Http\Controllers\HandlesOAuthErrors;
use League\OAuth2\Server\AuthorizationServer;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Passport's deny, answered to the client only by the request that ended its consent request
 * (docs/internals/mcp.md, "Signing in from a client").
 */
class DenyController
{
    use ConvertsPsrResponses, HandlesOAuthErrors;

    public function __construct(private readonly AuthorizationServer $server) {}

    public function deny(Request $request, ResponseInterface $psrResponse): Response
    {
        $session = $request->session();
        $token = $request->input('auth_token');

        // Unlike Passport's, a token that is not the session's leaves the session's request alone.
        if (! is_string($token) || ! is_string($session->get('authToken')) || ! hash_equals($session->get('authToken'), $token)) {
            return ConsentPage::ended($request, __('This connection request has expired. Please start again from the app.'));
        }

        /** @var Member $viewer */
        $viewer = $request->user();
        $outcome = DB::transaction(function () use ($session, $viewer, $request, $token): string {
            $locked = Member::whereKey($viewer->getKey())->lockForUpdate()->firstOrFail();
            if (! ReauthLogin::holds($session, $locked)) {
                return 'signed-out';
            }
            $row = ConsentRequests::matching($session, $locked, $request->input('request'), $token);

            return match (true) {
                $row === null => 'gone',
                ! ConsentRequests::end($row, 'denied') => 'ended',
                default => 'denied',
            };
        });

        if ($outcome === 'signed-out') {
            return ReauthLogin::relogin($request);
        }
        if ($outcome !== 'denied') {
            return ConsentPage::ended($request, $outcome === 'gone'
                ? __('This connection request has expired. Please start again from the app.')
                : __('This connection request has already ended.'));
        }

        $authRequest = ConsentRequests::sessionRequest($session) ?? throw new \LogicException('The row matched the session request.');
        $authRequest->setAuthorizationApproved(false);
        // Before the answer, which reaches the client as a thrown OAuth error rather than a return.
        $session->forget(['authToken', 'authRequest']);

        return $this->withErrorHandling(fn (): Response => $this->convertResponse(
            $this->server->completeAuthorizationRequest($authRequest, $psrResponse)
        ), $authRequest->getGrantTypeId() === 'implicit');
    }
}
