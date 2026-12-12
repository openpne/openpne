<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use App\Support\SameOriginReferer;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\TestCase;

class RefererRedirectTest extends TestCase
{
    public function test_app_code_never_redirects_to_the_raw_referer(): void
    {
        $found = [];
        $scanned = 0;
        foreach ([app_path(), base_path('routes')] as $dir) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir)) as $file) {
                /** @var SplFileInfo $file */
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $scanned++;
                $source = (string) file_get_contents($file->getPathname());
                $reads = $file->getFilename() === 'SameOriginReferer.php' ? [] : $this->refererReads($source);
                foreach ([$this->calls($source), $reads] as $hits) {
                    foreach ($hits as $line => $hit) {
                        $found[] = substr($file->getPathname(), strlen(base_path()) + 1).":{$line} {$hit}";
                    }
                }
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
            return \Back();
            return redirect()->back();
            return Redirect::back();
            $to = url()->previous();
            $to = app('url')->previous();
            $to = url()->previousPath();
            // back() in a comment
            $js = 'history.back()';
            $session->previousUrl();
            PHP;

        $this->assertSame([2 => 'back(', 3 => 'back(', 4 => '->back(', 5 => '::back(', 6 => '->previous(', 7 => '->previous(', 8 => '->previouspath('], $this->calls($source));
        $this->assertSame([2 => "'Referer'", 3 => '"HTTP_REFERER"'], $this->refererReads("<?php\n\$request->headers->get('Referer');\n\$request->server(\"HTTP_REFERER\");\n// referer\n"));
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
            $name = strtolower(ltrim($token->text, '\\'));
            if (! $token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) || ! in_array($name, ['back', 'previous', 'previouspath'], true) || ($tokens[$i + 1]->text ?? null) !== '(') {
                continue;
            }
            $before = $tokens[$i - 1] ?? null;
            $operator = $before !== null && $before->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON]) ? $before->text : '';
            if ($before !== null && $before->is(T_FUNCTION)) {
                continue;
            }
            if ($name !== 'back' && $operator === '') {
                continue;
            }
            $calls[$token->line] = $operator.$name.'(';
        }

        return $calls;
    }

    /** @return array<int, string> line => literal */
    private function refererReads(string $source): array
    {
        $reads = [];
        foreach (\PhpToken::tokenize($source) as $token) {
            if ($token->is(T_CONSTANT_ENCAPSED_STRING) && preg_match('/^(http_)?referer$/i', trim($token->text, '\'"'))) {
                $reads[$token->line] = $token->text;
            }
        }

        return $reads;
    }
}
