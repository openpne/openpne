<?php

declare(strict_types=1);

namespace Tests\Unit\Views;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class ClassicFileInputsShrinkTest extends TestCase
{
    public function test_every_view_with_a_file_input_loads_the_browser_shrink(): void
    {
        $root = dirname(__DIR__, 3).'/resources/views';
        $missing = [];
        $seen = 0;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $text = (string) file_get_contents($file->getPathname());
            if (preg_match('/type="file"/', $text) !== 1) {
                continue;
            }
            $seen++;
            if (! str_contains($text, "@include('partials.classic-image-shrink')")) {
                $missing[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }

        $this->assertGreaterThan(0, $seen);
        $this->assertSame([], $missing);
    }
}
