<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use FilesystemIterator;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Raising `members.session_generation` is left to `SessionRevocation`, and a pending email change's link ends when it
 * rises (docs/internals/sessions.md, "Revocation"). A split string, an assignment broken across lines, or a second writer in SessionRevocation or a NAMED file, passes.
 */
class SessionGenerationWritersTest extends TestCase
{
    private const WRITER = 'app/Auth/SessionRevocation.php';

    private const WRITE = '/(?:increment|decrement)(?:Quietly)?\(\s*[\'"]session_generation[\'"]|[\'"]session_generation[\'"]\s*=>(?!\s*[\'"]integer[\'"])|setAttribute\(\s*[\'"]session_generation[\'"]|->\s*session_generation\s*(?:(?:\*\*|\?\?|<<|>>|[-+*\/.%&|^])?=(?![=>])|\+\+|--)|(?:\+\+|--)\s*\$[\w\s>-]*->\s*session_generation\b/';

    /** Files that may name the column in a string: a multi-line, raw-SQL or variable write the line patterns miss still needs one. */
    private const NAMED = ['app/Auth/SessionRevocation.php', 'app/Models/Member.php', 'app/Upgrade/Steps/MemberUpgrade.php'];

    public function test_only_the_named_files_spell_the_session_generation_in_a_string(): void
    {
        $found = [];
        $root = base_path('app');
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            foreach (PhpToken::tokenize((string) file_get_contents($file->getPathname())) as $token) {
                if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE]) && preg_match('/\bsession_generation\b/', $token->text) === 1) {
                    $found[] = 'app/'.substr($file->getPathname(), strlen($root) + 1);

                    break;
                }
            }
        }
        sort($found);

        $this->assertSame(self::NAMED, $found);
    }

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
