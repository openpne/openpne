<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\SnsSettingService;
use App\Support\HexColor;
use App\Support\SiteLook;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SiteLookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->setLocale('en');
    }

    /** @param array<string, mixed> $changes */
    private static function look(array $changes = []): string
    {
        return (string) json_encode(array_replace_recursive([
            'openpneLook' => 1,
            'light' => array_map(static fn (array $color): string => $color['light'], SiteLook::COLORS),
            'dark' => array_map(static fn (array $color): string => $color['dark'], SiteLook::COLORS),
        ], $changes));
    }

    public function test_the_look_the_brief_shows_is_taken_as_an_ai_would_answer_with_it(): void
    {
        $brief = SiteLook::brief();
        $example = substr($brief, (int) strpos($brief, '{'), strrpos($brief, '}') - strpos($brief, '{') + 1);
        $read = SiteLook::read("Here it is:\n```json\n{$example}\n```\nEnjoy!");

        $this->assertSame([], $read['problems']);
        $this->assertNull($read['siteColor']);
        $this->assertStringContainsString('html:root:not([data-admin]):not(.dark){--background:#f5f6f7;', $read['css']);
        $this->assertStringContainsString('html:root:not([data-admin]).dark{--background:#100f0d;', $read['css']);
        // The ground behind the sign-in card, which is the shade of a marked row on a site without a look.
        $this->assertStringContainsString('--look-page:#f5f6f7;', $read['css']);
    }

    public function test_corners_and_text_size_are_set_only_where_they_differ_from_what_ships(): void
    {
        $plain = SiteLook::read('{"openpneLook":1,"corners":"standard","textSize":"standard"}');
        $this->assertSame(['', []], [$plain['css'], $plain['problems']]);

        $css = SiteLook::read('{"openpneLook":1,"corners":"round","textSize":"large"}')['css'];
        $this->assertStringContainsString('font-size:112.5%;', $css);
        $this->assertStringContainsString('--look-card:1.5rem;', $css);
        $this->assertStringNotContainsString('--background', $css);
    }

    /** @return array<string, array{string, string}> */
    public static function refused(): array
    {
        return [
            'no JSON' => ['a warm look', 'No look was found'],
            'broken JSON' => ['{"openpneLook":1,', 'No look was found'],
            'a list' => ['[{}]', 'openpneLook has to be 1'],
            'another version' => [self::look(['openpneLook' => 2]), 'openpneLook has to be 1'],
            'a name not in the format' => [self::look(['font' => 'serif']), 'font is not a name'],
            'a color not in the format' => [self::look(['light' => ['shadow' => '#000000']]), 'light.shadow is not a name'],
            'a color that would end the rule' => [self::look(['light' => ['page' => '#fff;}body{display:none']]), 'light.page has to be a color'],
            'a color left out' => ['{"openpneLook":1,"dark":{"page":"#000000"}}', 'dark.card is missing'],
            'corners not in the format' => [self::look(['corners' => 'bevel']), 'corners has to be square, standard, round'],
            'a dark ground in light' => [self::look(['light' => ['page' => '#101010']]), 'light.page has to be lighter than light.text'],
            'text too pale' => [self::look(['light' => ['quietText' => '#999999']]), 'light.quietText (#999999) on light.card (#ffffff) has a contrast of 2.84'],
        ];
    }

    #[DataProvider('refused')]
    public function test_a_look_that_cannot_be_used_says_what_to_change_and_gives_no_style(string $source, string $problem): void
    {
        $read = SiteLook::read($source);

        $this->assertSame('', $read['css']);
        $this->assertStringContainsString($problem, implode("\n", $read['problems']));
    }

    /** Whatever colors pass, those reckoned from them can be read too. */
    public function test_what_is_reckoned_from_a_look_can_be_read(): void
    {
        mt_srand(20261226);
        $taken = 0;
        for ($i = 0; $i < 4000; $i++) {
            $color = static fn (int $from, int $to): string => sprintf('#%02x%02x%02x', mt_rand($from, $to), mt_rand($from, $to), mt_rand($from, $to));
            $light = $i % 2 === 0;
            [$ground, $ink] = $light ? [[190, 255], [0, 110]] : [[0, 70], [140, 255]];
            $read = SiteLook::read((string) json_encode(['openpneLook' => 1, $light ? 'light' : 'dark' => [
                'page' => $color(...$ground), 'card' => $color(...$ground), 'text' => $color(...$ink),
                'quietText' => $color(...$ink), 'line' => $color(0, 255), 'link' => $color(...$ink),
            ]]));
            if ($read['problems'] !== []) {
                continue;
            }
            $taken++;
            preg_match_all('/--([a-z-]+):(#[0-9a-f]{6});/', $read['css'], $found);
            $value = array_combine($found[1], $found[2]);
            foreach (['background', 'card', 'muted'] as $under) {
                foreach (['foreground', 'muted-foreground', 'link', 'destructive', 'sunday', 'saturday'] as $over) {
                    $this->assertGreaterThanOrEqual(4.5, HexColor::contrast($value[$over], $value[$under]), "{$over} on {$under}: {$read['css']}");
                }
            }
            // The fills behind text, as strong as the screens lay them (bg-tint/…, bg-destructive-tint/10, bg-initials).
            foreach ([
                ['look-tint', 0.6, ['foreground']], ['look-tint', 0.15, ['muted-foreground', 'link', 'sunday', 'saturday']],
                ['look-destructive-tint', 0.1, ['foreground', 'destructive']], ['look-initials', 1.0, ['foreground', 'look-initials-foreground']],
            ] as [$fill, $part, $texts]) {
                foreach (['background', 'card', 'muted'] as $under) {
                    foreach ($texts as $over) {
                        // A little under, as a mix is rounded to whole steps of a color.
                        $this->assertGreaterThanOrEqual(4.45, HexColor::contrast($value[$over], HexColor::mix($value[$under], $value[$fill], $part)), "{$over} on {$fill} on {$under}: {$read['css']}");
                    }
                }
            }
            foreach (['background', 'card', 'field'] as $under) {
                $this->assertGreaterThanOrEqual(3.0, HexColor::contrast($value['input'], $value[$under]), "input on {$under}: {$read['css']}");
            }
        }
        $this->assertGreaterThan(200, $taken);
    }

    /** Else a screen could lay a stronger fill under text than a look is reckoned for. */
    public function test_the_screens_lay_no_stronger_fill_behind_text(): void
    {
        $strongest = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('js'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            preg_match_all('/bg-tint\/(\d+)/', (string) file_get_contents($file->getPathname()), $found);
            $strongest = max($strongest, ...array_map(intval(...), $found[1] ?: [0]));
        }

        $this->assertSame(60, $strongest);
    }

    public function test_the_example_names_a_site_color_only_where_the_site_has_one(): void
    {
        $this->assertStringNotContainsString('"siteColor"', SiteLook::brief());

        app(SnsSettingService::class)->put(SnsSettingKey::BrandColor, '#16a34a');
        $this->assertStringContainsString('"siteColor": "#16a34a"', SiteLook::brief());
    }
}
