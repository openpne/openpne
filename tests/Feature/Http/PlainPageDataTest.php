<?php

namespace Tests\Feature\Http;

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Support\Header;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PlainPageDataTest extends TestCase
{
    /** @param  array<string, mixed>  $props */
    #[DataProvider('pages')]
    public function test_page_data_says_the_same_in_fewer_bytes(array $props): void
    {
        $sent = new JsonResponse(['props' => $props]);
        $before = $sent->getContent();
        $sent->headers->set(Header::INERTIA, 'true');

        $answer = (string) app(HandleInertiaRequests::class)->handle(Request::create('/'), fn () => $sent)->getContent();

        $this->assertSame(json_decode((string) $before, true), json_decode($answer, true));
        $this->assertLessThanOrEqual(strlen((string) $before), strlen($answer));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function pages(): array
    {
        return [
            'Japanese and an address' => [['body' => '日記 😀', 'url' => 'https://sns.example/diary/1']],
            'empty and odd values' => [['none' => [], 'object' => new \stdClass, 'line' => "\u{2028}</script>", 'number' => 0.1, 'large' => PHP_INT_MAX]],
            'a key that cannot be read back' => [['errors' => ["\0odd" => '日本']]],
        ];
    }

    public function test_japanese_and_addresses_are_not_escaped(): void
    {
        $sent = (new JsonResponse(['title' => '日記/1']))->withHeaders([Header::INERTIA => 'true']);

        $answer = app(HandleInertiaRequests::class)->handle(Request::create('/'), fn () => $sent);

        $this->assertSame('{"title":"日記/1"}', $answer->getContent());
    }
}
