<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\MarkdownText;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The rendered-HTML cache keeps a large body's output without changing it; see docs/internals/body-text.md. */
class MarkdownTextCacheTest extends TestCase
{
    private function large(string $unit = "- a\n* a\n"): string
    {
        return substr(str_repeat($unit, 2048), 0, 4096);
    }

    #[Test]
    public function a_large_body_is_cached_and_a_hit_equals_a_fresh_render(): void
    {
        $body = $this->large();
        $fresh = MarkdownText::render($body)->toHtml();

        $rows = $this->cacheRows();
        $this->assertCount(1, $rows, 'a body at the threshold is kept');
        $this->assertSame($fresh, $rows[0], 'the kept value is the rendered HTML itself');
        // A second render returns byte-for-byte the same, whether from the cache or a re-render.
        $this->assertSame($fresh, MarkdownText::render($body)->toHtml());
    }

    #[Test]
    public function a_short_body_is_never_cached(): void
    {
        Cache::flush();
        MarkdownText::render('今日は**いい**天気です。https://example.com/');
        $this->assertSame([], $this->cacheRows());
    }

    #[Test]
    public function the_preview_path_does_not_cache(): void
    {
        Cache::flush();
        MarkdownText::render($this->large(), cache: false);
        $this->assertSame([], $this->cacheRows());
    }

    #[Test]
    public function editing_a_body_does_not_serve_the_old_html(): void
    {
        $before = MarkdownText::render($this->large("- a\n"))->toHtml();
        $after = MarkdownText::render($this->large("- b\n"))->toHtml();

        $this->assertNotSame($before, $after);
        $this->assertSame($after, MarkdownText::render($this->large("- b\n"))->toHtml());
    }

    #[Test]
    public function a_cached_body_is_kept_per_locale(): void
    {
        // The external-link "opens in a new tab" notice is translated, so the locale is part of the
        // key: a body first viewed in one language must not serve that notice to a later viewer in
        // another.
        $body = $this->large()."\n[go](https://external.example.com/)\n";

        app()->setLocale('ja');
        $ja = MarkdownText::render($body)->toHtml();

        app()->setLocale('en');
        $en = MarkdownText::render($body)->toHtml();

        $this->assertStringContainsString('新しいタブで開く', $ja);
        $this->assertStringContainsString('Opens in a new tab', $en);
        $this->assertNotSame($ja, $en, 'a locale change must not serve the other locale\'s notice from the cache');
        // And each locale is served its own render on a repeat.
        app()->setLocale('ja');
        $this->assertSame($ja, MarkdownText::render($body)->toHtml());
    }

    /** @return list<string> every cached value (the array store keeps them in memory under test) */
    private function cacheRows(): array
    {
        $store = Cache::store()->getStore();
        $property = new \ReflectionProperty($store, 'storage');
        $property->setAccessible(true);

        return array_values(array_map(static fn (array $row): string => $row['value'], $property->getValue($store)));
    }
}
