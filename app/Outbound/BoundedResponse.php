<?php

declare(strict_types=1);

namespace App\Outbound;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\MessageInterface;

/**
 * Guzzle adds each header name of an answer with `withAddedHeader()`, which copies the ones already
 * there, so the cost grows with the square of their number; it runs in PHP between libcurl's reads, where no
 * timeout reaches. A throw here is what refuses the answer.
 */
final class BoundedResponse extends Response
{
    /** Far more names than a real answer carries. */
    public const MAX_HEADERS = 500;

    private int $added = 0;

    public function withAddedHeader(string $name, $value): MessageInterface
    {
        if ($this->added >= self::MAX_HEADERS) {
            throw new \RuntimeException('The response has too many headers.');
        }

        $new = parent::withAddedHeader($name, $value);
        $new->added = $this->added + 1;

        return $new;
    }
}
