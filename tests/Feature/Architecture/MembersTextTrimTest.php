<?php

namespace Tests\Feature\Architecture;

use FilesystemIterator;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * PHP's trim() leaves the full-width space a Japanese input method types, and the invisible characters, so a text of
 * nothing else passes for a filled one. Str::trim() takes them, as the TrimStrings middleware does to what a form
 * sends. Where the code handles what people wrote, trim() stands only with the characters it is to take.
 */
class MembersTextTrimTest extends TestCase
{
    /** The rest of app/ reads URLs, files, command output and settings keys. */
    private const DIRECTORIES = ['Admin', 'Features', 'Http', 'Listeners', 'Mail', 'Mcp', 'Providers'];

    /** @var array<string, string> the file that may, with the reason */
    private const ALLOWED = [
        'Admin/Settings/Screens/TermSettings.php' => 'App\Upgrade\TermValue decides by the same characters which terms of OpenPNE 3 are kept',
    ];

    public function test_what_people_wrote_is_trimmed_of_every_space(): void
    {
        $found = [];
        foreach (self::DIRECTORIES as $directory) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path($directory), FilesystemIterator::SKIP_DOTS)) as $file) {
                $path = substr($file->getPathname(), strlen(app_path()) + 1);
                foreach ($this->bareTrims((string) file_get_contents($file->getPathname())) as $line) {
                    $found[$path][] = $line;
                }
            }
        }

        $this->assertSame([], array_diff_key($found, self::ALLOWED), 'Use Str::trim(), or give trim() the characters to take.');
        $this->assertSame([], array_diff_key(self::ALLOWED, $found), 'This file no longer needs its line in ALLOWED.');
    }

    public function test_it_tells_the_two_apart(): void
    {
        $this->assertSame([2, 3, 4, 9], $this->bareTrims("<?php\ntrim(\$a);\ntrim(implode(', ', \$a));\narray_map(trim(...), \$a);\ntrim(\$a, '/');\nStr::trim(\$a);\n\$a->trim();\n// trim(\$a)\narray_map('trim', \$a);\n"));
    }

    /** @return list<int> the lines that call trim() with the text alone */
    private function bareTrims(string $code): array
    {
        $tokens = array_values(array_filter(PhpToken::tokenize($code), static fn (PhpToken $token): bool => ! $token->isIgnorable()));
        $lines = [];
        foreach ($tokens as $i => $token) {
            if ($token->is(["'trim'", '"trim"']) && in_array($tokens[$i - 1]->text ?? '', ['(', ','], true)) {
                $lines[] = $token->line; // as a callable

                continue;
            }
            if (! $token->is(['trim', '\trim']) || ($tokens[$i + 1]->text ?? '') !== '(' || ($tokens[$i - 1] ?? null)?->is([T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_FUNCTION]) === true) {
                continue;
            }
            for ($depth = 1, $j = $i + 2; $depth > 0; $j++) {
                $depth += match ($tokens[$j]->text) {
                    '(', '[', '{', '${' => 1,
                    ')', ']', '}' => -1,
                    default => 0,
                };
                // A comma right before the closing parenthesis is only a style.
                if ($depth === 1 && $tokens[$j]->text === ',' && $tokens[$j + 1]->text !== ')') {
                    continue 2;
                }
            }
            $lines[] = $token->line;
        }

        return $lines;
    }
}
