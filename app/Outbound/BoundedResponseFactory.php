<?php

declare(strict_types=1);

namespace App\Outbound;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;

/** Given to every client that talks to an address the operator did not choose. */
final class BoundedResponseFactory implements ResponseFactoryInterface
{
    public function createResponse(int $code = 200, string $reasonPhrase = ''): ResponseInterface
    {
        return new BoundedResponse($code, [], null, '1.1', $reasonPhrase);
    }
}
