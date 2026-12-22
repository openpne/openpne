<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * updateOrInsert reads whether the row exists and then writes, so two first saves of one key both insert and
 * one fails on the duplicate; an upsert is one statement. The upgrade runs alone and is left out.
 */
class UpdateOrInsertTest extends TestCase
{
    public function test_no_request_or_command_checks_for_a_row_before_writing_it(): void
    {
        $offending = [];
        $root = base_path('app');
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = 'app/'.substr($file->getPathname(), strlen($root) + 1);
            if ($file->getExtension() === 'php' && ! str_starts_with($path, 'app/Upgrade/') && str_contains((string) file_get_contents($file->getPathname()), '->updateOrInsert(')) {
                $offending[] = $path;
            }
        }

        $this->assertSame([], $offending);
    }
}
