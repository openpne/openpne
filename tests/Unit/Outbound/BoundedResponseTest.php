<?php

declare(strict_types=1);

namespace Tests\Unit\Outbound;

use App\Outbound\BoundedResponse;
use App\Outbound\BoundedResponseFactory;
use App\Outbound\CurlClientFactory;
use App\Outbound\PushClientFactory;
use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;
use PHPUnit\Framework\TestCase;

class BoundedResponseTest extends TestCase
{
    public function test_it_takes_as_many_headers_as_the_bound_and_refuses_one_more(): void
    {
        $response = (new BoundedResponseFactory)->createResponse(404, 'Gone away');

        for ($i = 0; $i < BoundedResponse::MAX_HEADERS; $i++) {
            $response = $response->withAddedHeader("x-{$i}", 'v');
        }

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('Gone away', $response->getReasonPhrase());
        $this->assertCount(BoundedResponse::MAX_HEADERS, $response->getHeaders());

        $this->expectException(\RuntimeException::class);
        $response->withAddedHeader('one-more', 'v');
    }

    public function test_both_clients_make_their_responses_with_it(): void
    {
        foreach ([(new CurlClientFactory)->make(), (new PushClientFactory)->make([RequestOptions::RESPONSE_FACTORY => null])] as $client) {
            $this->assertInstanceOf(Client::class, $client);
            $this->assertInstanceOf(BoundedResponseFactory::class, $client->getConfig(RequestOptions::RESPONSE_FACTORY));
        }
    }
}
