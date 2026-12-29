<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\SnsSettingService;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

/**
 * A text of an administrator with a format of its own: each setting that has a SnsSettingKey::formatKey(). One written as
 * HTML is printed as stored while the host allows it, and sanitized once it does not (docs/internals/security.md, "Administrator content").
 */
final readonly class OperatorText
{
    public function __construct(private string $text, private OperatorTextFormat $format) {}

    public static function stored(SnsSettingService $settings, SnsSettingKey $key): self
    {
        return new self((string) $settings->get($key), $settings->get(self::formatKey($key)));
    }

    /** @return array{offered: bool, help: string} HTML is offered, too, where it is in use though no longer allowed, so that it can be left */
    public static function html(SnsSettingService $settings, SnsSettingKey $key): array
    {
        // Modern puts the text in through innerHTML; Classic, which draws the policy pages alone of these, prints it.
        $onClassic = $key->group() === SettingGroup::SitePolicy && SurfaceResolver::classicAvailable();

        return [
            'offered' => OperatorContent::rawHtml() || $settings->get(self::formatKey($key)) === OperatorTextFormat::Html,
            'help' => match (true) {
                ! OperatorContent::rawHtml() => __('This site no longer allows HTML, so only its text, links, pictures, lists and tables are shown.'),
                ! $onClassic => __('Shown as written. A <script> does not run here: put it in HTML insertion settings.'),
                SurfaceResolver::modernAvailable() => __('Shown as written. On the Modern screens a <script> does not run here: put it in HTML insertion settings.'),
                default => __('Shown as written.'),
            },
        ];
    }

    public static function formatRule(SnsSettingService $settings, SnsSettingKey $key): Enum
    {
        $rule = Rule::enum(OperatorTextFormat::class);

        return self::html($settings, $key)['offered'] ? $rule : $rule->only(OperatorTextFormat::Markdown);
    }

    /** @return array{body: string, bodyHtml: string}|null null when nothing would show */
    public function printed(): ?array
    {
        if (Str::trim($this->text) === '') {
            return null;
        }
        $html = match (true) {
            $this->format === OperatorTextFormat::Markdown => MarkdownText::renderOperator($this->text)->toHtml(),
            $this->isRaw() => $this->text,
            default => MarkdownText::sanitizeOperatorHtml($this->text)->toHtml(),
        };

        // On a Modern page a script does no more than a comment, and alone they would leave an empty box.
        return self::draws($html, script: false) ? ['body' => $this->text, 'bodyHtml' => $html] : null;
    }

    /** For a Classic page, which prints it unescaped; null when nothing would show. */
    public function classic(): ?string
    {
        if ($this->isRaw()) {
            return self::draws($this->text, script: true) ? $this->text : null;
        }
        $html = $this->printed()['bodyHtml'] ?? null;

        return $html === null ? null : '<div class="markdownBody">'.$html.'</div>';
    }

    public function plainText(): string
    {
        return Str::trim($this->format === OperatorTextFormat::Html ? MarkdownText::plainTextOfHtml($this->text) : MarkdownText::plainText($this->text));
    }

    private static function draws(string $html, bool $script): bool
    {
        return Str::trim((string) preg_replace($script ? '~<!--.*?-->~s' : '~<!--.*?-->|<script\b.*?</script\s*>~is', '', $html)) !== '';
    }

    private function isRaw(): bool
    {
        return $this->format === OperatorTextFormat::Html && OperatorContent::rawHtml();
    }

    private static function formatKey(SnsSettingKey $key): SnsSettingKey
    {
        return $key->formatKey() ?? throw new \LogicException("{$key->value} has no format.");
    }
}
