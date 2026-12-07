<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Raising `members.session_generation` is left to `SessionRevocation`, whose `revokeMember()` also deletes
 * the pending email change (docs/internals/sessions.md, "Revocation"). Lines are matched one at a time, so a
 * write split across lines, made through raw SQL or with the column in a variable passes.
 */
class SessionGenerationWritersTest extends TestCase
{
    private const WRITER = 'app/Auth/SessionRevocation.php';

    private const WRITE = '/(?:increment|decrement)(?:Quietly)?\(\s*[\'"]session_generation[\'"]|[\'"]session_generation[\'"]\s*=>(?!\s*[\'"]integer[\'"])|setAttribute\(\s*[\'"]session_generation[\'"]|->\s*session_generation\s*(?:=(?![=>])|\+=|-=|\+\+|--)/';

    public function test_only_the_revocation_writes_the_session_generation(): void
    {
        $offending = [];
        $root = base_path('app');
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $path = 'app/'.substr($file->getPathname(), strlen($root) + 1);
            if ($path === self::WRITER) {
                continue;
            }
            foreach (file($file->getPathname()) ?: [] as $number => $line) {
                if (preg_match(self::WRITE, $line) === 1) {
                    $offending[] = $path.':'.($number + 1);
                }
            }
        }

        $this->assertSame([], $offending, 'members.session_generation written outside '.self::WRITER);
        $this->assertMatchesRegularExpression(self::WRITE, (string) file_get_contents(base_path(self::WRITER)), 'the writer no longer matches the pattern this test pins');
    }
}
