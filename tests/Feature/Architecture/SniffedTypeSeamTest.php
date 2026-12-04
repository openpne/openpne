<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/** Pins how app/ reads a type off the bytes, through App\Files\SniffedType; a vendor reading one inside a rule, a Storage call or a decoder is not seen here. */
class SniffedTypeSeamTest extends TestCase
{
    public function test_finfo_is_asked_only_by_sniffed_type(): void
    {
        $this->assertSame(['app/Files/SniffedType.php'], $this->filesContaining('/new \\\\?finfo\b|finfo_(open|buffer|file)\(|FinfoMimeTypeDetector|FileinfoMimeTypeGuesser|mime_content_type\(|(->|::)mimeType\(/i'));
    }

    public function test_an_uploads_own_type_is_read_through_sniffed_type(): void
    {
        $this->assertSame([], $this->linesWhere('/->getMimeType\(\)/', '/SniffedType::readAs\([^;]*->getMimeType\(\)/', ['app/Files/SniffedType.php']));
    }

    public function test_a_filament_fields_accepted_types_carry_the_raw_names(): void
    {
        $this->assertSame([], $this->linesWhere('/->acceptedFileTypes\(/', '/->acceptedFileTypes\(SniffedType::withRawNames\(/'));
    }

    /**
     * @param  list<string>  $except
     * @return list<string> file:line of each line matching $needle but not $through
     */
    private function linesWhere(string $needle, string $through, array $except = []): array
    {
        $found = [];
        foreach ($this->filesContaining($needle) as $file) {
            if (in_array($file, $except, true)) {
                continue;
            }
            foreach (preg_split('/\R/', (string) file_get_contents(base_path($file))) ?: [] as $i => $line) {
                if (preg_match($needle, $line) === 1 && preg_match($through, $line) !== 1) {
                    $found[] = "{$file}:".($i + 1);
                }
            }
        }

        return $found;
    }

    /** @return list<string> */
    private function filesContaining(string $needle): array
    {
        $found = [];
        foreach ((new Finder)->files()->in(base_path('app'))->name('*.php')->contains($needle) as $file) {
            $found[] = str_replace(base_path().'/', '', $file->getRealPath());
        }
        sort($found);

        return $found;
    }
}
