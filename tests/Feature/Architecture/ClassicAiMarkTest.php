<?php

namespace Tests\Feature\Architecture;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * An AI account is told from a person wherever Classic draws a member's name (docs/internals/member-profile.md).
 * On Modern the types ask for it (`isAi` in the props of Avatar); a Blade view compiles without the mark. So a
 * `->name` drawn as text has the mark right after it, unless what it names is no member. A list
 * handed to a component carries `isAi` beside the name. A name within a sentence is not seen here.
 */
class ClassicAiMarkTest extends TestCase
{
    /** What the name is taken from, as the last word before `->name`: these are no members. */
    private const NOT_MEMBERS = ['group', 'event', 'topic', 'category', 'nominatingGroup'];

    /** @var array<string, string> the expression, by file, that needs no mark, with the reason */
    private const NO_AI_ACCOUNT = [
        'friend/link.blade.php $target' => 'an AI account is refused as a friend before the page is drawn',
        'member/show.blade.php $aiOwner' => 'the owner of an AI account is a person',
    ];

    public function test_a_members_name_is_followed_by_the_mark(): void
    {
        $root = resource_path('views').'/';
        $drawn = 0;
        $unmarked = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = substr($file->getPathname(), strlen($root));
            foreach ($this->namesDrawnIn((string) file_get_contents($file->getPathname())) as [$of, $line, $rest]) {
                if (in_array(preg_replace('/^.*[\$>]/', '', $of), self::NOT_MEMBERS, true)) {
                    continue;
                }
                $drawn++;
                // The link around the name is closed first.
                if (preg_match('~^(?:</(?:a|span)>)*<x-classic\.ai-mark :is-ai="'.preg_quote($of, '~').'\??->isAiAccount\(\)~', $rest) !== 1 && ! isset(self::NO_AI_ACCOUNT["{$path} {$of}"])) {
                    $unmarked[] = "{$path}:{$line} {$of}->name";
                }
            }
        }

        $this->assertGreaterThan(20, $drawn, 'Found too few names: the pattern no longer reads the views.');
        $this->assertSame([], $unmarked, 'Put <x-classic.ai-mark :is-ai="$member->isAiAccount()" /> right after the name, or name what it is of in NOT_MEMBERS.');
    }

    public function test_a_list_for_a_component_says_which_names_are_of_ai_accounts(): void
    {
        $lists = 0;
        $unmarked = [];
        foreach ([resource_path('views'), app_path('View')] as $root) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
                // The entries of one array that links to what it names; the arguments of a sentence have no url.
                preg_match_all('/\\[(?:[^\\[\\]]|\\[[^\\[\\]]*\\])*\\]/', (string) file_get_contents($file->getPathname()), $arrays);
                foreach ($arrays[0] as $array) {
                    if (! str_contains($array, "'url' =>") || preg_match("/'name' => \\$(?:\\w+->)*(\\w+)->name\\b/", $array, $of) !== 1 || in_array($of[1], self::NOT_MEMBERS, true)) {
                        continue;
                    }
                    $lists++;
                    if (! str_contains($array, "'isAi' =>")) {
                        $unmarked[] = substr($file->getPathname(), strlen(base_path()) + 1)." \${$of[1]}->name";
                    }
                }
            }
        }

        $this->assertGreaterThan(4, $lists, 'Found too few lists: the pattern no longer reads them.');
        $this->assertSame([], $unmarked, "Give 'isAi' => \$member->isAiAccount() beside the name, or name what it is of in NOT_MEMBERS.");
    }

    /** @return list<array{string, int, string}> what each name drawn as text is of, its line, and what follows it */
    private function namesDrawnIn(string $view): array
    {
        // Attributes and comments keep their length, so the offsets still give the line.
        $text = (string) preg_replace_callback('/\{\{--.*?--\}\}|(?<=[\w:-]=)"(?!\$[\w>?()-]*isAiAccount)(?:\{\{.*?\}\}|[^"{]|\{(?!\{))*"/s', fn (array $m): string => (string) preg_replace('/[^\n]/', ' ', $m[0]), $view);
        preg_match_all('/\{\{\s*(\$\w+(?:\??->\w+)*?)\??->name\b\s*(?:\?\?[^{}]*)?\}\}/', $text, $names, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        return array_map(fn (array $m): array => [$m[1][0], substr_count($text, "\n", 0, $m[0][1]) + 1, substr($text, $m[0][1] + strlen($m[0][0]), 200)], $names);
    }
}
