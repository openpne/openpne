<?php

namespace Tests\Feature\Support;

use App\Support\SameOriginReferer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SameOriginRefererTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function referers(): array
    {
        return [
            'a page under the root' => ['https://site.example/sns/diary/1', 'https://site.example/sns/diary/1'],
            'the root itself' => ['https://site.example/sns', 'https://site.example/sns'],
            'the root with a query' => ['https://site.example/sns?page=2', 'https://site.example/sns?page=2'],
            'a sibling path' => ['https://site.example/sns-evil/', 'fallback'],
            'a sibling path with a query' => ['https://site.example/sns-evil?x', 'fallback'],
            'the host above the root' => ['https://site.example/', 'fallback'],
            'a look-alike host' => ['https://site.example.evil/sns/', 'fallback'],
            'userinfo' => ['https://site.example@evil.example/sns/', 'fallback'],
            'scheme-relative' => ['//site.example/sns/', 'fallback'],
            'another scheme' => ['http://site.example/sns/', 'fallback'],
            'a relative path' => ['/sns/diary', 'fallback'],
        ];
    }

    /** @return array<string, array{string, string}> */
    public static function referersAtTheHostRoot(): array
    {
        return [
            'a page' => ['https://site.example/diary/1', 'https://site.example/diary/1'],
            'the root with a fragment' => ['https://site.example#top', 'https://site.example#top'],
            'userinfo' => ['https://site.example@evil.example/', 'fallback'],
            'userinfo after a port' => ['https://site.example:1@evil.example/', 'fallback'],
            'another port' => ['https://site.example:8443/', 'fallback'],
            'a look-alike host' => ['https://site.example.evil/', 'fallback'],
            'a backslash' => ['https://site.example\\evil.example/', 'fallback'],
        ];
    }

    #[DataProvider('referersAtTheHostRoot')]
    public function test_at_the_host_root_only_the_hosts_own_urls_are_followed(string $referer, string $expected): void
    {
        URL::forceRootUrl('https://site.example');
        URL::forceScheme('https');

        $request = Request::create('https://site.example/x', 'POST', server: ['HTTP_REFERER' => $referer]);

        $this->assertSame($expected, SameOriginReferer::or($request, 'fallback'));
    }

    #[DataProvider('referers')]
    public function test_only_a_full_url_under_the_root_is_followed(string $referer, string $expected): void
    {
        URL::forceRootUrl('https://site.example/sns');
        URL::forceScheme('https');

        $request = Request::create('https://site.example/sns/x', 'POST', server: ['HTTP_REFERER' => $referer]);

        $this->assertSame($expected, SameOriginReferer::or($request, 'fallback'));
    }
}
