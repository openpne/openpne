<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use ParseError;
use Tests\TestCase;

/** Blade leaves a directive right after a letter as text: `@endif@if` closes one block and opens none, `@endif@csrf` prints `@csrf`. */
class BladeViewsCompileTest extends TestCase
{
    public function test_every_view_compiles_whole(): void
    {
        $broken = [];
        foreach (File::allFiles(resource_path('views')) as $view) {
            if (! str_ends_with($view->getFilename(), '.blade.php')) {
                continue;
            }
            if (preg_match('/@[a-z]+@[a-z]+/i', $view->getContents(), $found) === 1) {
                $broken[] = "{$view->getRelativePathname()}: {$found[0]}";
            }
            try {
                token_get_all(Blade::compileString($view->getContents()), TOKEN_PARSE);
            } catch (ParseError $e) {
                $broken[] = "{$view->getRelativePathname()}: {$e->getMessage()}";
            }
        }

        $this->assertSame([], $broken);
    }
}
