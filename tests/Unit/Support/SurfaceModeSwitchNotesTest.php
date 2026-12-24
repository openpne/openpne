<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\SurfaceMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SurfaceModeSwitchNotesTest extends TestCase
{
    /** @return iterable<string, array{SurfaceMode, SurfaceMode}> */
    public static function switches(): iterable
    {
        foreach (SurfaceMode::cases() as $from) {
            foreach (SurfaceMode::cases() as $to) {
                if ($from !== $to) {
                    yield "{$from->value} to {$to->value}" => [$from, $to];
                }
            }
        }
    }

    #[DataProvider('switches')]
    public function test_each_switch_names_exactly_the_settings_it_hides(SurfaceMode $from, SurfaceMode $to): void
    {
        $notes = implode("\n", $to->switchNotes($from));

        $this->assertSame(
            $from->classicAvailable() && ! $to->classicAvailable(),
            str_contains($notes, 'The Classic settings'),
        );
        $this->assertSame(
            $from->modernAvailable() && ! $to->modernAvailable(),
            str_contains($notes, 'The Modern parts of the Site look settings'),
        );
        $this->assertSame($from->coexists() && $to->coexists(), str_contains($notes, 'phones stay on Modern'));
        $this->assertSame($from->coexists() && ! $to->coexists(), str_contains($notes, 'once both are shown'));
        $this->assertSame(! $from->coexists() && $to->coexists(), str_contains($notes, 'chose before applies again'));
        $this->assertStringEndsWith('You can switch back at any time.', $notes);
    }
}
