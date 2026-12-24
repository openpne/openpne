<?php

declare(strict_types=1);

namespace App\Features\Reactions;

use Illuminate\Support\HtmlString;

/**
 * The options every Classic box offers. A page has a box for each post and reply, and they differ only in
 * which ones the viewer holds, so the options are drawn once and filled in for each
 * box. Scoped to the request, never static.
 */
final class ClassicPicker
{
    /** @var list<array<string, mixed>>|null the vocabulary was drawn from */
    private ?array $drawn = null;

    private string $html = '';

    /**
     * @param  list<array{emoji: string, effect: string, face?: array<string, string|null>}>  $vocabulary
     * @param  list<array{emoji: string, mine: bool}>  $chips
     */
    public function draw(array $vocabulary, array $chips, string $delete): HtmlString
    {
        if ($this->drawn !== $vocabulary) {
            $this->html = view('reactions._classic-picker', ['vocabulary' => $vocabulary])->render();
            $this->drawn = $vocabulary;
        }

        $mine = array_column(array_filter($chips, static fn (array $chip): bool => $chip['mine']), 'emoji', 'emoji');
        $fill = [];
        foreach ($vocabulary as $i => $option) {
            $held = isset($mine[$option['emoji']]);
            $fill[self::pressed($i)] = $held ? ' formaction="'.e($delete).'" aria-pressed="true"' : ' aria-pressed="false"';
        }

        return new HtmlString(strtr($this->html, $fill));
    }

    /** What stands in the drawing for whether an option is held. Tokens and names are escaped there, so none can hold a "<". */
    public static function pressed(int $i): string
    {
        return "<pressed:{$i}>";
    }
}
