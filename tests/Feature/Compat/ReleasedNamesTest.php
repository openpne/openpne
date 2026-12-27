<?php

declare(strict_types=1);

namespace Tests\Feature\Compat;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\NamesOutsideTheCode;
use Tests\TestCase;

/**
 * Says so when a name that a release had is gone, since a member's link, an AI client, a site's CSS or its .env may
 * hold it. The lists in tests/Fixtures/released-names are of the last release, so what only `main` had goes freely.
 * A name goes on purpose with a line in removed.txt, which says why. docs/releasing.md says when the lists are brought up.
 */
class ReleasedNamesTest extends TestCase
{
    use RefreshDatabase;

    private const DIRECTORY = 'tests/Fixtures/released-names/';

    /** @return array<string, array{string}> */
    public static function lists(): array
    {
        return array_map(fn (string $list): array => [$list], [
            'addresses' => 'addresses', 'ai-tools' => 'ai-tools', 'classic' => 'classic', 'commands' => 'commands', 'env' => 'env',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (is_string($release = getenv('RELEASED_NAMES_OF')) && $release !== '') {
            $this->bringUpTo($release);
        }
    }

    #[DataProvider('lists')]
    public function test_a_released_name_is_still_there_or_its_removal_is_explained(string $list): void
    {
        $gone = array_filter(
            array_diff($this->released($list), NamesOutsideTheCode::present()[$list]),
            fn (string $name): bool => ! NamesOutsideTheCode::isRequiredArgument($name) && ! $this->isExplained($list, $name),
        );

        $this->assertSame([], array_values($gone), "A release had these {$list}. Keep them (an address can redirect), or, to remove one "
            ."on purpose, add the line `{$list}: <name> # <why, and what takes its place>` to ".self::DIRECTORY.'removed.txt and say it in docs/upgrade-notes.md. '
            .'The line of a tool or a command covers its arguments and options.');
    }

    public function test_a_released_tool_needs_no_argument_it_did_not_need(): void
    {
        $this->assertSame([], $this->newlyRequired(), 'A client that calls these tools as the last release described them is refused now. Make the argument '
            .'optional, or add the line `ai-tools: <tool> needs <argument> # <why>` to '.self::DIRECTORY.'removed.txt and say it in docs/upgrade-notes.md.');
    }

    public function test_a_line_in_removed_txt_says_why_and_is_true(): void
    {
        $now = NamesOutsideTheCode::present();
        $wrong = [];

        foreach ($this->removed() as $list => $names) {
            foreach ($names as $name => $why) {
                $there = in_array($name, $now[$list], true);
                $wrong["{$list}: {$name}"] = match (true) {
                    $why === '' => 'does not say why',
                    NamesOutsideTheCode::isRequiredArgument($name) => $there ? null : 'it is not required, so take the line out',
                    ! in_array($name, $this->released($list), true) => 'no release had it',
                    $there => 'it is there again, so take the line out',
                    default => null,
                };
            }
        }

        $this->assertSame([], array_filter($wrong), self::DIRECTORY.'removed.txt');
    }

    /** The section of a release opens once the one before it has been cut (docs/releasing.md). */
    public function test_the_lists_are_of_the_release_before_the_one_in_the_making(): void
    {
        preg_match_all('/^## (\d\S+)$/m', (string) file_get_contents(base_path('docs/upgrade-notes.md')), $sections);
        $release = trim((string) file_get_contents(base_path(self::DIRECTORY.'release.txt')));

        $this->assertContains($release, array_slice($sections[1], 0, 2), "The lists are of {$release}. At the commit {$sections[1][1]} was cut from, run "
            ."`RELEASED_NAMES_OF={$sections[1][1]} php artisan test --filter=ReleasedNamesTest`, and commit what it writes.");
    }

    /** @return list<string> */
    private function released(string $list): array
    {
        return array_values(array_filter(explode("\n", (string) @file_get_contents(base_path(self::DIRECTORY.$list.'.txt')))));
    }

    private function isExplained(string $list, string $name): bool
    {
        foreach (array_keys($this->removed()[$list] ?? []) as $removed) {
            if ($name === $removed || str_starts_with($name, $removed.' ')) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function newlyRequired(): array
    {
        $released = $this->released('ai-tools');

        return array_values(array_filter(
            array_diff(NamesOutsideTheCode::present()['ai-tools'], $released),
            fn (string $name): bool => NamesOutsideTheCode::isRequiredArgument($name)
                && in_array(strstr($name, ' ', true), $released, true)
                && ! $this->isExplained('ai-tools', $name),
        ));
    }

    /** @return array<string, array<string, string>> list => name => why */
    private function removed(): array
    {
        $removed = [];

        foreach ($this->released('removed') as $line) {
            if (! str_starts_with($line, '#')) {
                $this->assertMatchesRegularExpression('/^[a-z-]+: .+/', $line, "removed.txt: `{$line}` is not `<list>: <name> # <why>`");
                [$list, $rest] = explode(': ', $line, 2);
                [$name, $why] = explode(' # ', $rest.' # ', 2);
                $removed[$list][trim($name)] = trim($why, ' #');
            }
        }

        return $removed;
    }

    /** Adds this checkout's names. One that is gone, or newly required, is left for the tests to ask why. */
    private function bringUpTo(string $release): void
    {
        $unexplained = $this->newlyRequired();

        foreach (NamesOutsideTheCode::toList() as $list => $names) {
            $kept = array_filter($this->released($list), fn (string $name): bool => ! NamesOutsideTheCode::isRequiredArgument($name) || in_array($name, $names, true));
            $names = array_unique([...$kept, ...array_diff($names, $unexplained)]);
            sort($names, SORT_STRING);
            file_put_contents(base_path(self::DIRECTORY.$list.'.txt'), implode("\n", $names)."\n");
        }

        file_put_contents(base_path(self::DIRECTORY.'release.txt'), $release."\n");
    }
}
