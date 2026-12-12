<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use App\Support\SameOriginReferer;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\TestCase;

/** A redirect back to where a form was goes through SameOriginReferer, never back() or url()->previous(). */
class RefererRedirectTest extends TestCase
{
    public function test_app_code_never_redirects_to_the_raw_referer(): void
    {
        $found = [];
        $scanned = 0;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path())) as $file) {
            /** @var SplFileInfo $file */
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $scanned++;
            foreach ($this->calls((string) file_get_contents($file->getPathname())) as $line => $call) {
                $found[] = substr($file->getPathname(), strlen(base_path()) + 1).":{$line} {$call}";
            }
        }

        $this->assertGreaterThan(500, $scanned, 'Scanned too few files — the walk is broken.');
        $this->assertSame([], $found, 'Use '.SameOriginReferer::class.'::or() or a route() instead.');
    }

    public function test_the_scan_sees_each_form_and_skips_strings_and_comments(): void
    {
        $source = <<<'PHP'
            <?php
            return back();
            return redirect()->back();
            return Redirect::back();
            $to = url()->previous();
            $to = app('url')->previous();
            // back() in a comment
            $js = 'history.back()';
            $session->previousUrl();
            PHP;

        $this->assertSame([2 => 'back(', 3 => '->back(', 4 => '::back(', 5 => '->previous(', 6 => '->previous('], $this->calls($source));
    }

    /** @return array<int, string> line => call */
    private function calls(string $source): array
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($source),
            fn (\PhpToken $t): bool => ! $t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
        ));
        $calls = [];
        foreach ($tokens as $i => $token) {
            if (! $token->is(T_STRING) || ! in_array($token->text, ['back', 'previous'], true) || ($tokens[$i + 1]->text ?? null) !== '(') {
                continue;
            }
            $before = $tokens[$i - 1] ?? null;
            $operator = $before !== null && $before->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON]) ? $before->text : '';
            if ($before !== null && $before->is(T_FUNCTION)) {
                continue;
            }
            if ($token->text === 'previous' && $operator === '') {
                continue;
            }
            $calls[$token->line] = $operator.$token->text.'(';
        }

        return $calls;
    }
}
