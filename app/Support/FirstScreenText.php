<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\HtmlString;

/** A plain body as resources/js/components/user-text.tsx draws it, for a first screen. */
final class FirstScreenText
{
    /** What stands around it keeps the line breaks, so none is written twice. */
    public static function of(string $text): HtmlString
    {
        return new HtmlString(str_replace(['<br />', '<a href='], ['', '<a class="break-all text-link underline" href='], BodyText::render($text)->toHtml()));
    }
}
