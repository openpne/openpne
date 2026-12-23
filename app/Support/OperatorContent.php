<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\SnsSettingService;
use Illuminate\Foundation\ViteException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Vite;

/**
 * Decides how administrator-written page content prints; the Classic `<head>` insert and the Modern
 * inserts, having no Markdown form, print only under rawHtml() (docs/internals/security.md, "Administrator content").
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

    public static function modernHead(): string
    {
        return self::modernInsert(SnsSettingKey::ModernHtmlHead);
    }

    public static function modernBodyEnd(): string
    {
        return self::modernInsert(SnsSettingKey::ModernHtmlBodyEnd);
    }

    private static function modernInsert(SnsSettingKey $key): string
    {
        if (! self::rawHtml() || ShellInsertions::withheld()) {
            return '';
        }

        return (string) app(SnsSettingService::class)->get($key);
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

    /** What render() wrapped, for a slot whose skin styles a div by its place in the box; null when it wrapped nothing. */
    public static function unwrapped(string $rendered): ?string
    {
        // Raw HTML may hold a div of this class of its own.
        return ! self::rawHtml() && preg_match('~^<div class="markdownBody">(.*)</div>$~s', $rendered, $match) === 1 ? $match[1] : null;
    }

    /** The inline content of render() output that is a single paragraph, for a slot that sits inside a `<p>`; null for anything else. */
    public static function inlineParagraph(string $rendered): ?string
    {
        return preg_match('~^<div class="markdownBody"><p>((?:(?!</?p\b).)*)</p>\s*</div>$~s', $rendered, $match) === 1
            ? '<span class="markdownBody">'.$match[1].'</span>'
            : null;
    }
}
