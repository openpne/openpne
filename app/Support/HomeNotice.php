<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\SnsSettingService;
use Illuminate\Support\Str;

/**
 * The notice on top of the Modern home. One written as HTML is printed as stored while the host allows it, and as the
 * Markdown it converts to once it does not (docs/internals/security.md, "Administrator content").
 */
final readonly class HomeNotice
{
    public function __construct(private string $text, private HomeNoticeFormat $format) {}

    public static function stored(SnsSettingService $settings): self
    {
        return new self((string) $settings->get(SnsSettingKey::HomeNotice), $settings->get(SnsSettingKey::HomeNoticeFormat));
    }

    /** Whether the editor offers HTML: also where it is in use though no longer allowed, so that it can be left. */
    public static function takesHtml(SnsSettingService $settings): bool
    {
        return OperatorContent::rawHtml() || $settings->get(SnsSettingKey::HomeNoticeFormat) === HomeNoticeFormat::Html;
    }

    /** @return array{body: string, bodyHtml: string}|null null when nothing would show */
    public function printed(): ?array
    {
        if (Str::trim($this->text) === '') {
            return null;
        }
        $html = $this->format === HomeNoticeFormat::Html && OperatorContent::rawHtml()
            ? $this->text
            : MarkdownText::renderOperator($this->markdown())->toHtml();

        return Str::trim($html) === '' ? null : ['body' => $this->text, 'bodyHtml' => $html];
    }

    public function plainText(): string
    {
        return Str::trim(MarkdownText::plainText($this->markdown()));
    }

    private function markdown(): string
    {
        return $this->format === HomeNoticeFormat::Html ? OperatorHtmlMarkdown::convert($this->text)->markdown : $this->text;
    }
}
