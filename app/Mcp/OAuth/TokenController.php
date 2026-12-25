<?php

declare(strict_types=1);

namespace App\Mcp\OAuth;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * One transaction around the exchange, so the member lock LockedAccessTokenRepository takes holds
 * until the new rows are committed and a grant that lost a single-use race leaves nothing behind.
 *
 * No exchange or refresh reads `scope`: a token carries what the person granted, whatever the client names (RFC 6749,
 * 3.3 lets the server decide). A client that could drop a scope at a refresh would drop the one whose absence tells an
 * older grant, and reach what the person left out (McpAbilities::reachesMessages()).
 */
class TokenController extends AccessTokenController
{
    public function issueToken(ServerRequestInterface $psrRequest, ResponseInterface $psrResponse): Response
    {
        $psrRequest = $psrRequest->withParsedBody(Arr::except((array) $psrRequest->getParsedBody(), 'scope'));

        return DB::transaction(fn (): Response => parent::issueToken($psrRequest, $psrResponse), attempts: 3);
    }
}
