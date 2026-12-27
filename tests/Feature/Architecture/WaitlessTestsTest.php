<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Tests that wait, or that read the clock of the machine, are slow or fail on some day of the year. Held for the
 * folders below, whose tests were written to it.
 */
class WaitlessTestsTest extends TestCase
{
    private const array FOLDERS = ['tests/Feature/GroupEvent', 'tests/Feature/Member', 'tests/Feature/Timeline'];

    /** Matched against the code with its comments taken out and its strings as {@see code()} leaves them. */
    private const array FORBIDDEN = [
        'waits' => '/(?<!function )(?<![\w>:$])\\\\?(?:u?sleep|time_nanosleep)\s*\(|\bSleep::(?:for|until|u?sleep)\(/',
        'waits for the queue: give --sleep => 0' => '/(?:call\w*|artisan)\(\s*\'queue:(?:listen|work(?![^;]*--sleep(?:\' => |=)\'?0\b))/',
        'reads the machine\'s clock: use now(), which the test sets' => '/(?<!function )(?<![\w>:$])\\\\?(?:(?:time|microtime|hrtime|getdate)\s*\(|(?:date|gmdate|idate|strtotime)\s*\([^,()]*\)|date_create(?:_immutable)?\s*\((?!\s*\'\d{4}-))|new \\\\?DateTime(?:Immutable)?\b(?!\s*\(\s*(?:\'\d{4}-|\$))|->dateTime(?:Between|This\w+)?\(/',
        'gives the clock back to the machine' => '/->travelBack\(|setTestNow\(\s*\)/',
    ];

    public function test_no_test_waits_or_reads_the_machines_clock(): void
    {
        $found = [];
        $files = Finder::create()->files()->name('*.php')->in(array_map(base_path(...), self::FOLDERS));
        foreach ($files as $file) {
            foreach ($this->faults($file->getContents()) as $fault) {
                $found[] = $file->getFilename().': '.$fault;
            }
        }

        $this->assertGreaterThan(0, count($files));
        $this->assertSame([], $found);
    }

    #[DataProvider('sources')]
    public function test_the_scan_sees_each_form(string $source, int $faults): void
    {
        $this->assertCount($faults, $this->faults("<?php\n{$source}"));
    }

    /** @return iterable<string, array{string, int}> */
    public static function sources(): iterable
    {
        yield 'sleep' => ['sleep(1);', 1];
        yield 'usleep' => ['\usleep(20);', 1];
        yield 'the queue' => ["Artisan::call('queue:work', ['--stop-when-empty' => true]);", 1];
        yield 'the queue without a wait' => ["Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);", 0];
        yield 'time' => ['$at = time();', 1];
        yield 'a new DateTime' => ['$at = new \DateTimeImmutable();', 1];
        yield 'the queue with a wait' => ["Artisan::call('queue:work', ['--sleep' => 3]);", 1];
        yield 'the queue in one string' => ["Artisan::call('queue:work --stop-when-empty --sleep=0');", 0];
        yield 'the queue, listened to' => ["\$this->artisan('queue:listen');", 1];
        yield "Laravel's sleep" => ['Sleep::for(1)->seconds();', 1];
        yield 'date' => ["\$at = date('Y-m-d');", 1];
        yield 'date of a time' => ["\$at = date('Y-m-d', \$at);", 0];
        yield 'strtotime' => ["\$at = strtotime('tomorrow');", 1];
        yield 'date_create' => ['$at = date_create();', 1];
        yield 'a DateTime from now' => ["\$at = new \DateTimeImmutable('+1 week');", 1];
        yield 'a DateTime without brackets' => ['$at = new DateTime;', 1];
        yield 'a DateTime of a day' => ["\$at = new \DateTimeImmutable('2026-10-10');", 0];
        yield 'a made-up time near now' => ["\$at = fake()->dateTimeBetween('now', '+1 week');", 1];
        yield 'the clock given back' => ['$this->travelBack();', 1];
        yield 'words alike' => ["private function time(string \$at): string { return DB::raw('time(created_at) sleep(1)'); }", 0];
        yield 'the clock of the test' => ['$at = now()->time(); $this->travel(5)->seconds(); // sleep(1)', 0];
    }

    /** @return list<string> */
    private function faults(string $source): array
    {
        $code = $this->code($source);

        return array_keys(array_filter(self::FORBIDDEN, fn (string $pattern): bool => preg_match($pattern, $code) === 1));
    }

    /** The code without comments; a string that names neither a day nor the queue is left empty, as its words are no code. */
    private function code(string $source): string
    {
        return implode('', array_map(fn (\PhpToken $token): string => match (true) {
            $token->is([T_COMMENT, T_DOC_COMMENT]) => '',
            ! $token->is(T_CONSTANT_ENCAPSED_STRING) => $token->text,
            preg_match('/^.(?:\d{4}-|queue:|--sleep)/', $token->text) === 1 => "'".substr($token->text, 1, -1)."'",
            default => "''",
        }, \PhpToken::tokenize($source)));
    }
}
