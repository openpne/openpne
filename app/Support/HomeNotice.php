<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\SnsSettingService;
use Illuminate\Support\Str;

/**
 * The notice on top of the Modern home. One written as HTML is printed as stored while the host allows it, and
 * sanitized once it does not (docs/internals/security.md, "Administrator content").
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
        $html = match (true) {
            $this->format === HomeNoticeFormat::Markdown => MarkdownText::renderOperator($this->text)->toHtml(),
            OperatorContent::rawHtml() => $this->text,
            default => MarkdownText::sanitizeOperatorHtml($this->text)->toHtml(),
        };

        // Neither a comment nor a script does anything here, and alone they would leave an empty box.
        return Str::trim((string) preg_replace('~<!--.*?-->|<script\b.*?</script\s*>~is', '', $html)) === '' ? null : ['body' => $this->text, 'bodyHtml' => $html];
    }

    public function plainText(): string
    {
        return Str::trim($this->format === HomeNoticeFormat::Html ? MarkdownText::plainTextOfHtml($this->text) : MarkdownText::plainText($this->text));
    }
}
