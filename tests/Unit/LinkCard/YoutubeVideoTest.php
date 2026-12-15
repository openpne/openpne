<?php

declare(strict_types=1);

namespace Tests\Unit\LinkCard;

use App\LinkCard\YoutubeVideo;
use App\Support\BodyFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class YoutubeVideoTest extends TestCase
{
    /**
     * @return array<string, array{string, string|null, int|null}>
     */
    public static function urls(): array
    {
        return [
            'watch' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'dQw4w9WgXcQ', null],
            'watch, v not first' => ['https://www.youtube.com/watch?feature=share&v=dQw4w9WgXcQ', 'dQw4w9WgXcQ', null],
            // OpenPNE 3 bodies hold the query entity-encoded.
            'watch, &amp;' => ['http://www.youtube.com/watch?feature=share&amp;v=dQw4w9WgXcQ&amp;t=90', 'dQw4w9WgXcQ', 90],
            'bare host' => ['https://youtube.com/watch?v=dQw4w9WgXcQ', 'dQw4w9WgXcQ', null],
            'mobile' => ['https://m.youtube.com/watch?v=dQw4w9WgXcQ', 'dQw4w9WgXcQ', null],
            'jp, which OpenPNE 3 linked' => ['http://jp.youtube.com/watch?v=dQw4w9WgXcQ', 'dQw4w9WgXcQ', null],
            'upper-case host' => ['https://WWW.YouTube.COM/watch?v=dQw4w9WgXcQ', 'dQw4w9WgXcQ', null],
            'short link' => ['https://youtu.be/dQw4w9WgXcQ?t=1m30s', 'dQw4w9WgXcQ', 90],
            'shorts' => ['https://www.youtube.com/shorts/dQw4w9WgXcQ', 'dQw4w9WgXcQ', null],
            'live' => ['https://www.youtube.com/live/dQw4w9WgXcQ?start=5', 'dQw4w9WgXcQ', 5],
            'embed' => ['https://www.youtube.com/embed/dQw4w9WgXcQ', 'dQw4w9WgXcQ', null],
            'flash-era /v/ with options in the path' => ['http://www.youtube.com/v/dQw4w9WgXcQ&hl=ja&fs=1', 'dQw4w9WgXcQ', null],
            'start in h m s' => ['https://youtu.be/dQw4w9WgXcQ?t=1h2m3s', 'dQw4w9WgXcQ', 3723],
            'start in seconds with s' => ['https://youtu.be/dQw4w9WgXcQ?t=90s', 'dQw4w9WgXcQ', 90],
            'start past a day is capped' => ['https://youtu.be/dQw4w9WgXcQ?t=99999999', 'dQw4w9WgXcQ', 86400],
            'unreadable start plays from the beginning' => ['https://youtu.be/dQw4w9WgXcQ?t=soon', 'dQw4w9WgXcQ', null],
            'zero start is no start' => ['https://youtu.be/dQw4w9WgXcQ?t=0', 'dQw4w9WgXcQ', null],
            'id too short' => ['https://youtu.be/dQw4w9WgXc', null, null],
            'id too long' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQQ', null, null],
            'id with a quote' => ['https://www.youtube.com/watch?v=dQw4w9WgX"Q', null, null],
            'id with a trailing newline' => ["https://www.youtube.com/watch?v=dQw4w9WgXcQ\n", null, null],
            'repeated v, the last one wins' => ['https://www.youtube.com/watch?v=aaaaaaaaaaa&v=dQw4w9WgXcQ', 'dQw4w9WgXcQ', null],
            'v as an array' => ['https://www.youtube.com/watch?v[]=dQw4w9WgXcQ', null, null],
            'short link with a deeper path' => ['https://youtu.be/dQw4w9WgXcQ/extra', null, null],
            'music is another product' => ['https://music.youtube.com/watch?v=dQw4w9WgXcQ', null, null],
            'look-alike host' => ['https://www.youtube.com.example.test/watch?v=dQw4w9WgXcQ', null, null],
            'userinfo' => ['https://user@www.youtube.com/watch?v=dQw4w9WgXcQ', null, null],
            'odd port' => ['https://www.youtube.com:8443/watch?v=dQw4w9WgXcQ', null, null],
            'other scheme' => ['ftp://www.youtube.com/watch?v=dQw4w9WgXcQ', null, null],
            'channel page' => ['https://www.youtube.com/@someone', null, null],
            'playlist only' => ['https://www.youtube.com/playlist?list=PL0123456789', null, null],
        ];
    }

    #[DataProvider('urls')]
    public function test_from_url(string $url, ?string $id, ?int $start): void
    {
        $video = YoutubeVideo::fromUrl($url);

        $this->assertSame($id, $video?->id);
        $this->assertSame($start, $video?->start);
    }

    public function test_the_watch_url_is_rebuilt_from_the_id_and_start(): void
    {
        $this->assertSame('https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=90', YoutubeVideo::fromUrl('https://youtu.be/dQw4w9WgXcQ?t=90&si=tracking')?->watchUrl());
        $this->assertSame('https://www.youtube.com/watch?v=dQw4w9WgXcQ', YoutubeVideo::fromUrl('https://m.youtube.com/watch?v=dQw4w9WgXcQ#x')?->watchUrl());
    }

    public function test_each_video_once_in_the_order_first_linked(): void
    {
        $text = "https://youtu.be/aaaaaaaaaaa https://example.com https://www.youtube.com/watch?v=bbbbbbbbbbb\nhttps://www.youtube.com/watch?v=aaaaaaaaaaa&t=10";

        $this->assertSame(['aaaaaaaaaaa', 'bbbbbbbbbbb'], array_map(fn (YoutubeVideo $v) => $v->id, YoutubeVideo::inText($text, BodyFormat::Plain)));
    }

    public function test_a_markdown_code_span_is_not_a_video(): void
    {
        $this->assertSame([], YoutubeVideo::inText('`https://youtu.be/aaaaaaaaaaa`', BodyFormat::Markdown));
        $this->assertCount(1, YoutubeVideo::inText('[a talk](https://youtu.be/aaaaaaaaaaa)', BodyFormat::Markdown));
    }

    public function test_op3_finds_what_its_renderer_links(): void
    {
        $this->assertCount(1, YoutubeVideo::inText('<op:b>https://youtu.be/aaaaaaaaaaa</op:b>', BodyFormat::Op3));
        $this->assertCount(1, YoutubeVideo::inText('&lt;op:b&gt;https://youtu.be/aaaaaaaaaaa&lt;/op:b&gt;', BodyFormat::Op3));
        // Linked only up to the tag, so no video: the reader sees `https://www.you` as the link.
        $this->assertSame([], YoutubeVideo::inText('https://www.you<op:b>tube</op:b>.com/watch?v=aaaaaaaaaaa', BodyFormat::Op3));
    }
}
