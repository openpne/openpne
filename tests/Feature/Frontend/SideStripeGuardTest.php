<?php

namespace Tests\Feature\Frontend;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * A box with one thick edge is banned under resources/js (docs/internals/notices.md). Hairlines and the
 * 2px a connecting line uses pass; a quotation's line is authored content and lives in app.css.
 */
class SideStripeGuardTest extends TestCase
{
    /** A left, right, start or end border of 3px and up, in the spellings one would reach for; not every way CSS has. */
    private const STRIPE = '/(?<![\w-])border-[lrsex]-(?:[3-9]|\d{2,}|\[(?:length:)?(?:[3-9]|\d{2,})[\d.]*px\]|\[(?:length:)?[\d.]+r?em\])(?![\w-])/';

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

        $this->assertSame([], $offenders, 'A thick side border — say the status with the tint and an icon (docs/internals/notices.md): '.implode(', ', $offenders));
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
            'an arbitrary width in rem' => ['border-l-[0.25rem]', true],
            'both sides' => ['border-x-4', true],
            'an arbitrary hairline' => ['border-l-[1px]', false],
            'a hairline' => ['border-l', false],
            'a connecting line' => ['border-l-2', false],
            'a color' => ['border-l-warning', false],
            'the top' => ['border-t-4', false],
        ];
    }
}
