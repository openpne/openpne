<?php

declare(strict_types=1);

namespace App\SiteCheck;

use App\Outbound\CappedStream;
use Closure;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\RequestOptions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;

/**
 * Fetches an address the operator gave this site, APP_URL or openpne:check's --parent-url, never one
 * a member typed, which is why it bypasses App\Outbound.
 */
final class SiteFetcher
{
    private const TIMEOUT_SECONDS = 10;

    public const MAX_BYTES = 64 * 1024;

    /** For a body as large as an upload. */
    private const UPLOAD_TIMEOUT_SECONDS = 30;

    /** @param array<string, string> $headers */
    public function get(string $url, array $headers = []): FetchedPage
    {
        return $this->fetch($headers, self::TIMEOUT_SECONDS, fn (PendingRequest $request): Response => $request->get($url));
    }

    /**
     * Sends $bytes of nothing in particular.
     *
     * @param  array<string, string>  $headers
     */
    public function post(string $url, int $bytes, array $headers = []): FetchedPage
    {
        // Made as it is sent, as a site may take uploads larger than the command line's memory_limit.
        $left = $bytes;
        $body = new PumpStream(static function (int $length) use (&$left): string|false {
            $piece = str_repeat('0', min($length, $left));
            $left -= strlen($piece);

            return $piece === '' ? false : $piece;
        }, ['size' => $bytes]);

        return $this->fetch($headers, self::UPLOAD_TIMEOUT_SECONDS, fn (PendingRequest $request): Response => $request->withBody($body, 'application/octet-stream')->post($url));
    }

    /**
     * @param  array<string, string>  $headers
     * @param  Closure(PendingRequest): Response  $send
     */
    private function fetch(array $headers, int $timeout, Closure $send): FetchedPage
    {
        try {
            $response = $send(Http::withoutRedirecting()
                ->connectTimeout(self::TIMEOUT_SECONDS)
                ->timeout($timeout)
                ->withOptions(['curl' => [CURLOPT_CERTINFO => true]])
                ->withMiddleware(self::cappedBody())
                ->withHeaders($headers));
        } catch (ConnectionException $e) {
            return new FetchedPage(null, '', null, $e->getMessage());
        }

        return new FetchedPage($response->status(), $response->body(), $response->header('Location') ?: null, certificate: self::certificate($response));
    }

    /** @return array{from: int, to: int}|null */
    private static function certificate(Response $response): ?array
    {
        $told = $response->handlerStats()['certinfo'][0] ?? [];
        $from = strtotime((string) ($told['Start date'] ?? ''));
        $to = strtotime((string) ($told['Expire date'] ?? ''));

        return $from === false || $to === false ? null : ['from' => $from, 'to' => $to];
    }

    /** A transfer cut at the cap is handed on with its status and first bytes, which is all a verdict reads. */
    public static function cappedBody(): callable
    {
        return static fn (callable $next): callable => static function (RequestInterface $request, array $options) use ($next): PromiseInterface {
            $sink = new CappedStream(Utils::streamFor(''), self::MAX_BYTES);
            $options[RequestOptions::SINK] = $sink;

            return $next($request, $options)->otherwise(static function (mixed $reason) use ($request, $sink): mixed {
                if ($reason instanceof ResponseException && $sink->wasCapped()) {
                    $sink->rewind();

                    return $reason->getResponse()->withBody($sink);
                }

                // Laravel throws a cut 4xx or 5xx carrying its response as a RequestException, not a ConnectionException.
                return Create::rejectionFor($reason instanceof ResponseException ? new NetworkException($reason->getMessage(), $request, $reason) : $reason);
            });
        };
    }
}
