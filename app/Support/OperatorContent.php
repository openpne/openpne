<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Foundation\ViteException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Vite;

/**
 * Decides how administrator-written Classic page content prints; the `<head>` insert, having no Markdown
 * form, prints only under rawHtml() (docs/internals/security.md, "Administrator content").
 */
final class OperatorContent
{
    public static function rawHtml(): bool
    {
        return (bool) config('openpne.security.operator_raw_html');
    }

    /** A missing manifest or manifest entry logs a one-line warning, without the trace a report would write on every page view, and prints nothing. */
    public static function jqueryScript(): string
    {
        if (! self::rawHtml() || ! config('openpne.security.operator_jquery') || ShellInsertions::withheld()) {
            return '';
        }

        try {
            return '<script src="'.e(Vite::asset('node_modules/jquery/dist/jquery.min.js')).'"></script>';
        } catch (ViteException $e) {
            Log::warning('OPENPNE_OPERATOR_JQUERY is on but the build has no jQuery: '.$e->getMessage());

            return '';
        }
    }

    /** @return string what the page prints unescaped: the stored HTML in raw mode, sanitized Markdown output otherwise */
    public static function render(?string $raw, ?string $markdown): string
    {
        if (self::rawHtml()) {
            return (string) $raw;
        }

        $html = MarkdownText::renderOperator($markdown)->toHtml();

        return $html === '' ? '' : '<div class="markdownBody">'.$html.'</div>';
    }

    /** The inline content of render() output that is a single paragraph, for a slot that sits inside a `<p>`; null for anything else. */
    public static function inlineParagraph(string $rendered): ?string
    {
        return preg_match('~^<div class="markdownBody"><p>((?:(?!</?p\b).)*)</p>\s*</div>$~s', $rendered, $match) === 1
            ? '<span class="markdownBody">'.$match[1].'</span>'
            : null;
    }
}
