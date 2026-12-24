<?php

namespace Tests\Feature\Frontend;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * A box with one thick edge is banned under resources/js (docs/internals/boxes.md). Hairlines and the
 * 2px a connecting line uses pass; a quotation's line is authored content and lives in app.css.
 */
class SideStripeGuardTest extends TestCase
{
    /** A left, right, start or end border of 3px and up, or of an arbitrary width. */
    private const STRIPE = '/(?<![\w-])border-[lrse]-(?:[3-9]|\d{2,}|\[(?:length:)?[\d.]+\w*\])(?![\w-])/';

    public function test_no_box_has_a_thick_side(): void
    {
        $offenders = [];
        $base = resource_path('js');
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (in_array($file->getExtension(), ['ts', 'tsx'], true) && preg_match(self::STRIPE, (string) file_get_contents($file->getPathname())) === 1) {
                $offenders[] = str_replace($base.'/', '', $file->getPathname());
            }
        }
        sort($offenders);

        $this->assertSame([], $offenders, 'A thick side border — say the status with the tint and an icon (docs/internals/boxes.md): '.implode(', ', $offenders));
    }

    #[DataProvider('classes')]
    public function test_what_counts_as_a_stripe(string $class, bool $stripe): void
    {
        $this->assertSame($stripe, preg_match(self::STRIPE, "rounded-md {$class} px-4") === 1);
    }

    /** @return array<string, array{string, bool}> */
    public static function classes(): array
    {
        return [
            'the usual stripe' => ['border-l-4', true],
            'behind a variant' => ['lg:border-s-4', true],
            'an arbitrary width' => ['border-l-[3px]', true],
            'a hairline' => ['border-l', false],
            'a connecting line' => ['border-l-2', false],
            'a color' => ['border-l-warning', false],
            'the top' => ['border-t-4', false],
        ];
    }
}
