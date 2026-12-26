<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\SnsSettingService;

/**
 * A look of the Modern screens in a format of its own: what an AI writes and an administrator pastes
 * (docs/internals/site-look.md). It names a few colors for each mode, and the rest is reckoned from them here, so that
 * a look made for one release still fits the screens of a later one.
 */
final class SiteLook
{
    public const VERSION = 1;

    /** What each color is, by its name in the format, with what it is as shipped. */
    public const COLORS = [
        'page' => ['light' => '#f5f6f7', 'dark' => '#100f0d'],
        'card' => ['light' => '#ffffff', 'dark' => '#1b1917'],
        'text' => ['light' => '#252421', 'dark' => '#f4f3f1'],
        'quietText' => ['light' => '#68645d', 'dark' => '#a5a39d'],
        'line' => ['light' => '#dfdeda', 'dark' => '#343331'],
        'link' => ['light' => '#0064d2', 'dark' => '#61a6ff'],
    ];

    /** Radii in rem: field, card, tile, then Tailwind's sm, md, lg, xl and 2xl. */
    public const CORNERS = [
        'square' => [0.125, 0.125, 0.25, 0.0625, 0.125, 0.125, 0.1875, 0.25],
        'standard' => null,
        'round' => [0.875, 1.5, 2, 0.5, 0.75, 1, 1.25, 1.75],
    ];

    public const TEXT_SIZES = ['standard' => null, 'large' => '112.5%'];

    /** Colors with a meaning of their own, kept as shipped as far as they can be read on the look's grounds. */
    private const MEANINGS = [
        'destructive' => ['#c0000d', '#ff6467', 4.5],
        'sunday' => ['#c2181d', '#ff7d78', 4.5],
        'saturday' => ['#0160c1', '#72adfb', 4.5],
        'success' => ['#2aa34f', '#4fb768', 3.0],
        'info' => ['#2987c8', '#50a0dd', 3.0],
    ];

    /** The style of the look this site has, or ''. */
    public static function css(): string
    {
        $stored = (string) app(SnsSettingService::class)->get(SnsSettingKey::SiteLook);

        return $stored === '' ? '' : self::read($stored)['css'];
    }

    /**
     * An answer pasted whole is taken too: what is read runs from its first brace to its last.
     *
     * @return array{css: string, siteColor: ?string, problems: list<string>} no style while there is a problem
     */
    public static function read(string $source): array
    {
        $start = strpos($source, '{');
        $end = strrpos($source, '}');
        $look = $start === false || $end === false ? null : json_decode(substr($source, $start, max(0, $end - $start + 1)), true, 8);
        if (! is_array($look)) {
            return self::refused([__('No look was found in it. It has to be one JSON object, whole and without comments.')]);
        }

        $problems = [];
        if (($look['openpneLook'] ?? null) !== self::VERSION) {
            $problems[] = __(':name has to be :values.', ['name' => 'openpneLook', 'values' => (string) self::VERSION]);
        }
        foreach (array_diff(array_keys($look), ['openpneLook', 'siteColor', 'light', 'dark', 'corners', 'textSize']) as $name) {
            $problems[] = __(':name is not a name of this format.', ['name' => self::shown($name)]);
        }
        foreach (['corners' => self::CORNERS, 'textSize' => self::TEXT_SIZES] as $name => $choices) {
            if (isset($look[$name]) && ! (is_string($look[$name]) && array_key_exists($look[$name], $choices))) {
                $problems[] = __(':name has to be :values.', ['name' => $name, 'values' => implode(', ', array_keys($choices))]);
            }
        }
        $siteColor = $look['siteColor'] ?? null;
        if ($siteColor !== null && ! self::isColor($siteColor)) {
            $problems[] = __(':name has to be a color such as #2563eb.', ['name' => 'siteColor']);
        }

        $css = '';
        foreach (['light', 'dark'] as $mode) {
            if (! isset($look[$mode])) {
                continue;
            }
            [$rules, $found] = self::mode($mode, $look[$mode]);
            $css .= $rules;
            array_push($problems, ...$found);
        }
        if ($problems !== []) {
            return self::refused($problems);
        }

        $radii = self::CORNERS[$look['corners'] ?? 'standard'];
        $size = self::TEXT_SIZES[$look['textSize'] ?? 'standard'];
        $shape = $size === null ? '' : "font-size:{$size};";
        foreach ($radii === null ? [] : array_combine(['look-field', 'look-card', 'look-tile', 'radius-sm', 'radius-md', 'radius-lg', 'radius-xl', 'radius-2xl'], $radii) as $name => $rem) {
            $shape .= "--{$name}:{$rem}rem;";
        }

        return [
            'css' => $css.($shape === '' ? '' : "html:root:not([data-admin]){{$shape}}"),
            'siteColor' => $siteColor === null ? null : strtolower($siteColor),
            'problems' => [],
        ];
    }

    /** @return array{string, list<string>} */
    private static function mode(string $mode, mixed $colors): array
    {
        if (! is_array($colors)) {
            return ['', [__(':name has to be an object of colors.', ['name' => $mode])]];
        }
        $problems = [];
        foreach (array_diff(array_keys($colors), array_keys(self::COLORS)) as $name) {
            $problems[] = __(':name is not a name of this format.', ['name' => $mode.'.'.self::shown($name)]);
        }
        foreach (array_keys(self::COLORS) as $name) {
            if (! self::isColor($colors[$name] ?? null)) {
                $problems[] = isset($colors[$name])
                    ? __(':name has to be a color such as #2563eb.', ['name' => "{$mode}.{$name}"])
                    : __(':name is missing.', ['name' => "{$mode}.{$name}"]);
            }
        }
        if ($problems !== []) {
            return ['', $problems];
        }

        ['page' => $page, 'card' => $card, 'text' => $text, 'quietText' => $quiet, 'line' => $line, 'link' => $link] = array_map(strtolower(...), $colors);
        // What the browser draws by itself, such as the icon of a date field, is light or dark with the mode.
        foreach (['page' => $page, 'card' => $card] as $name => $ground) {
            if ((HexColor::luminance($ground) > HexColor::luminance($text)) !== ($mode === 'light')) {
                $problems[] = $mode === 'light'
                    ? __(':ground has to be lighter than :text, as this is the light mode.', ['ground' => "light.{$name}", 'text' => 'light.text'])
                    : __(':ground has to be darker than :text, as this is the dark mode.', ['ground' => "dark.{$name}", 'text' => 'dark.text']);
            }
        }
        $shade = HexColor::mix($card, $text, $mode === 'light' ? 0.05 : 0.07);
        $grounds = ['page' => $page, 'card' => $card, '' => $shade];
        foreach (['text' => $text, 'quietText' => $quiet, 'link' => $link] as $name => $color) {
            foreach ($grounds as $on => $ground) {
                $ratio = HexColor::contrast($color, $ground);
                if ($ratio < 4.5) {
                    $problems[] = __(':name on :ground has a contrast of :ratio, and it needs :needed.', [
                        'name' => "{$mode}.{$name} ({$color})",
                        'ground' => $on === '' ? __('the shade of a marked row (:color, reckoned from card and text)', ['color' => $ground]) : "{$mode}.{$on} ({$ground})",
                        // Not rounded up to what it fails to reach.
                        'ratio' => number_format(floor($ratio * 100) / 100, 2),
                        'needed' => '4.5',
                    ]);
                }
            }
        }
        if ($problems !== []) {
            return ['', $problems];
        }

        $field = HexColor::mix($page, $card, 0.5);
        $edge = HexColor::readable($line, $text, [$page, $card, $field], 3.0);
        $values = [
            'background' => $page, 'look-page' => $page, 'field' => $field, 'card' => $card, 'border' => $line, 'input' => $edge, 'field-border' => $edge,
            'link' => $link, 'ring' => $link, 'muted-foreground' => $quiet,
            ...array_fill_keys(['muted', 'accent', 'secondary'], $shade),
            ...array_fill_keys(['foreground', 'card-foreground', 'accent-foreground', 'secondary-foreground', 'primary'], $text),
            'primary-foreground' => $card,
        ];
        foreach (self::MEANINGS as $name => [$light, $dark, $ratio]) {
            $values[$name] = HexColor::readable($mode === 'light' ? $light : $dark, $text, array_values($grounds), $ratio);
        }
        $css = '';
        foreach ($values as $name => $value) {
            $css .= "--{$name}:{$value};";
        }

        // Not in the admin panel, which draws with the same variables.
        return ['html:root:not([data-admin])'.($mode === 'light' ? ':not(.dark)' : '.dark')."{{$css}}", []];
    }

    /** The text for the administrator to hand to their AI: all it needs to know. */
    public static function brief(): string
    {
        $example = ['openpneLook' => self::VERSION, 'siteColor' => brand_color() ?? BrandColor::DEFAULT];
        foreach (['light', 'dark'] as $mode) {
            $example[$mode] = array_map(static fn (array $color): string => $color[$mode], self::COLORS);
        }
        $example += ['corners' => 'standard', 'textSize' => 'standard'];

        return implode("\n\n", [
            __('Make a look for ":name", a community site made with OpenPNE, where members write and read posts and talk to each other. First ask me what mood, picture or color to start from, unless I have told you. Then answer with one JSON object in a code block, which I paste into the admin panel of the site.', ['name' => sns_name()]),
            __('This is the site as it ships, in the format to use:'),
            (string) json_encode($example, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            implode("\n", [
                '- '.__('siteColor: the main buttons and the mark of the site, in both modes. Black or white is put on it, whichever reads better. Leave it out to keep the one it has.'),
                '- '.__('light and dark: members choose a mode, so make both. Leave one out to keep it as shipped. Each has all six colors.'),
                '- '.__('page: behind everything. card: the panels that hold posts and forms; it has to stand off from page. text: what is read. quietText: dates and notes. line: borders between things. link: links, chosen items and the ring around what has the focus.'),
                '- '.__('corners: square, standard or round. textSize: standard or large.'),
            ]),
            __('Write each color as #rrggbb. In light, page and card are lighter than text; in dark, darker. text, quietText and link need a contrast of 4.5:1 (WCAG) on page, on card, and on card mixed with 7% of text; aim for 5:1. The site reckons all other colors from these and refuses a look that cannot be read, saying what to change. There is nothing else to set: no fonts, pictures or CSS.'),
        ]);
    }

    private static function isColor(mixed $value): bool
    {
        return is_string($value) && HexColor::isValid($value);
    }

    private static function shown(int|string $name): string
    {
        return mb_strimwidth((string) $name, 0, 40, '…');
    }

    /**
     * @param  list<string>  $problems
     * @return array{css: string, siteColor: null, problems: list<string>}
     */
    private static function refused(array $problems): array
    {
        return ['css' => '', 'siteColor' => null, 'problems' => $problems];
    }
}
