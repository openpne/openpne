<?php

declare(strict_types=1);

namespace Tests\Unit\Docs;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * An installed site holds a release's copy of the update skill, and every later release has to be
 * where that copy leads.
 */
class AgentUpdateDocsTest extends TestCase
{
    private const string ROOT = __DIR__.'/../../..';

    private const string SKILL = '.agents/skills/updating-openpne/SKILL.md';

    private const string PROCEDURE = 'docs/updating-with-an-agent.md';

    /** @return list<array{string}> */
    public static function documents(): array
    {
        return [['AGENTS.md'], ['docs/README.ja.md'], ['docs/releasing.md'], [self::SKILL], [self::PROCEDURE], ['docs/installing-with-an-agent.md'], ['docs/ai-help-without-members-data.md'], ['docs/ai-help-without-members-data.ja.md'], ['docs/ai-help-steps.md'], ['docs/changing-the-source.md'], ['docs/upgrade-notes.md'], ['docs/updating.md'], ['docs/updating-without-a-stop.md'], ['docs/installing.md'], ['docs/upgrading-from-openpne3.md'], ['docs/installing-on-a-shared-host.md']];
    }

    public function test_the_skill_leads_to_the_procedure_of_the_release_it_downloads(): void
    {
        $skill = $this->read(self::SKILL);

        $this->assertMatchesRegularExpression('/\A---\nname: updating-openpne\ndescription: .+\n---\n/', $skill);
        $this->assertStringContainsString('openpne-<version>/'.self::PROCEDURE, $skill);
        $this->assertStringContainsString('openpne-<version>.tar.gz', $skill);
        $this->assertStringContainsString('SHA256SUMS', $skill);
        $this->assertStringContainsString(self::SKILL, $this->read('AGENTS.md'));
    }

    #[DataProvider('documents')]
    public function test_every_link_leads_somewhere(string $document): void
    {
        preg_match_all('/\]\((?!https?:)([^)#]*)(?:#([^)]+))?\)/', $this->read($document), $links, PREG_SET_ORDER);

        foreach ($links as $link) {
            $target = $link[1] === '' ? $document : dirname($document).'/'.$link[1];
            $this->assertFileExists(self::ROOT.'/'.$target, "$document links to $link[1]");

            if (isset($link[2])) {
                $this->assertContains($link[2], $this->anchors($target), "$document links to $link[1]#$link[2]");
            }
        }

        $this->assertFileExists(self::ROOT.'/'.$document);
    }

    #[DataProvider('documents')]
    public function test_the_archive_holds_the_document(string $document): void
    {
        $process = new Process(['git', 'check-attr', 'export-ignore', '--', $document], self::ROOT);
        $process->run();
        if (! $process->isSuccessful()) {
            $this->markTestSkipped('needs git and a checkout');
        }

        $this->assertSame("$document: export-ignore: unspecified\n", $process->getOutput());
    }

    private function read(string $path): string
    {
        return (string) file_get_contents(self::ROOT.'/'.$path);
    }

    /** @return list<string> */
    private function anchors(string $path): array
    {
        preg_match_all('/^#{1,6} (.+)$/m', $this->read($path), $headings);

        return array_map(
            fn (string $heading): string => str_replace(' ', '-', (string) preg_replace('/[^\p{L}\p{N} _-]/u', '', mb_strtolower($heading))),
            $headings[1],
        );
    }
}
