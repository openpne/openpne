<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * A picture someone posted says that it is one: a screen reader passes over `alt=""` without a word, and where the
 * picture is a link it reads out the address. An ornament of the page keeps the empty one. A picture whose address
 * a variable holds, and a text that comes out empty, are outside the sight of this.
 */
class ClassicPictureAltTest extends TestCase
{
    public function test_every_stored_picture_a_view_draws_has_a_text(): void
    {
        $pictures = 0;
        $silent = [];
        foreach (Finder::create()->files()->name('*.blade.php')->in(resource_path('views')) as $file) {
            foreach ($this->pictures($file->getContents()) as [$line, $hasText]) {
                $pictures++;
                if (! $hasText) {
                    $silent[] = $file->getRelativePathname().':'.$line;
                }
            }
        }

        $this->assertGreaterThan(10, $pictures, 'Found too few pictures: the pattern no longer reads the views.');
        $this->assertSame([], $silent, 'Give the picture an alt, such as "{{ __(\'Image\') }} {{ $image->number }}".');
    }

    #[DataProvider('markup')]
    public function test_the_scan_tells_a_text_from_none(string $markup, array $expected): void
    {
        $this->assertSame($expected, array_column($this->pictures($markup), 1));
    }

    /** @return iterable<string, array{string, list<bool>}> */
    public static function markup(): iterable
    {
        yield 'a text' => ['<img src="{{ $image->file->thumbnailUrl(48, 48) }}" alt="{{ __(\'Image\') }}">', [true]];
        yield 'an empty one' => ['<img src="{{ $image->file->thumbnailUrl(48, 48) }}" alt="">', [false]];
        yield 'none' => ['<img src="{{ $image->file->url() }}">', [false]];
        yield 'one in a link that has a name' => ['<a href="{{ $image->file->url() }}" aria-label="{{ __(\'Image\') }}"><div><img src="{{ $image->file->thumbnailUrl(48, 48) }}" alt=""></div></a>', [true]];
        yield 'one after such a link' => ['<a href="/" aria-label="Home">Home</a><img src="{{ $image->file->url() }}" alt="">', [false]];
        yield 'two on one line' => ['<img src="{{ $image->file->url() }}" alt=""><img src="{{ $image->file->url() }}" alt="{{ $name }}">', [false, true]];
        yield 'the component with a text' => ['<x-classic.image :file="$image->file" :size="120" :alt="$group->name" />', [true]];
        yield 'the component with an empty one' => ['<x-classic.image :file="$image->file" :size="120" alt="" />', [false]];
        yield 'an ornament' => ['<img src="{{ asset(\'images/icon_alert.gif\') }}" alt="">', []];
    }

    /** @return list<array{int, bool}> the line of each picture of a stored file, and whether it has a text */
    private function pictures(string $source): array
    {
        $found = [];
        $source = preg_replace_callback('/\{\{--.*?--\}\}/s', static fn (array $comment): string => preg_replace('/[^\n]/', ' ', $comment[0]), $source);
        preg_match_all('/<(?:img|x-classic\.image)\b(?:\{\{.*?\}\}|"(?:\{\{.*?\}\}|[^"])*"|[^">])*>/s', $source, $tags, PREG_OFFSET_CAPTURE);
        foreach ($tags[0] as [$tag, $offset]) {
            if (str_starts_with($tag, '<img') && preg_match('/->(?:thumbnailUrl|url)\(/', $tag) !== 1) {
                continue;
            }
            $before = substr($source, 0, $offset);
            $link = strrpos($before, '<a ');
            $inNamedLink = $link !== false && ! str_contains(substr($before, $link), '</a>') && str_contains(substr($before, $link), 'aria-label="');
            $found[] = [substr_count($before, "\n") + 1, $inNamedLink || preg_match('/\s:?alt="[^"]/', $tag) === 1];
        }

        return $found;
    }
}
