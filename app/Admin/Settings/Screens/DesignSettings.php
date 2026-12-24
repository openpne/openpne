<?php

declare(strict_types=1);

namespace App\Admin\Settings\Screens;

use App\Admin\ClassicAppearance;
use App\Admin\Settings\SettingField;
use App\Admin\Settings\SettingSection;
use App\Admin\Settings\SettingsScreen;
use App\Services\SnsSettingService;
use App\Support\OperatorContent;
use App\Support\OperatorCss;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use App\Support\SurfaceResolver;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Which of the HTML and the Markdown keys it edits follows {@see OperatorContent::rawHtml()}; the values of the mode not in force keep what is stored. */
final class DesignSettings extends SettingsScreen
{
    use ClassicAppearance {
        note as private classicNote;
    }

    private const array FOOTERS = [SnsSettingKey::FooterBefore, SnsSettingKey::FooterAfter, SnsSettingKey::FooterBeforeMarkdown, SnsSettingKey::FooterAfterMarkdown];

    protected static int $navigationSort = 6;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedPaintBrush;

    public static function getNavigationLabel(): string
    {
        return __('Custom CSS & HTML');
    }

    public static function groups(): array
    {
        return [SettingGroup::Design];
    }

    public function note(): ?string
    {
        return SurfaceResolver::coexists() && OperatorContent::rawHtml()
            ? __('What you set here applies only to the Classic screens and does not reach phones: every phone visitor gets the Modern screens, which take their HTML from HTML insertion settings.')
            : $this->classicNote();
    }

    public function links(): array
    {
        return [HtmlInsertionSettings::class];
    }

    public function component(): string
    {
        return 'design-settings';
    }

    public function sections(): array
    {
        $raw = OperatorContent::rawHtml();
        $inserts = [];
        $footers = [];
        foreach (SnsSettingKey::inGroup(SettingGroup::Design) as $key) {
            if ($key === SnsSettingKey::CustomCss || $key->isOperatorMarkdown() === $raw) {
                continue;
            }
            $field = SettingField::textarea($key, rows: 4);
            in_array($key, self::FOOTERS, true) ? $footers[] = $field : $inserts[] = $field;
        }

        $css = SettingField::textarea(SnsSettingKey::CustomCss, rows: 12);
        $format = $raw ? null : __('Markdown is available.');

        return [
            SettingSection::of($raw ? $css : $css->help(self::otherHostsNote())),
            SettingSection::of(...$inserts)->titled($raw ? __('HTML insertion') : __('Page inserts'), $format),
            SettingSection::of(...$footers)->titled(__('Footer'), $format),
        ];
    }

    protected function extraProps(): array
    {
        return ['previousHtml' => $this->previousHtml()];
    }

    /**
     * Stored rows only, so a default that was never saved is not shown as previous content.
     *
     * @return list<array{label: string, html: string}> the operator HTML the site no longer shows
     */
    private function previousHtml(): array
    {
        if (OperatorContent::rawHtml()) {
            return [];
        }

        $keys = array_filter(
            SnsSettingKey::inGroup(SettingGroup::Design),
            static fn (SnsSettingKey $key): bool => $key !== SnsSettingKey::CustomCss && ! $key->isOperatorMarkdown(),
        );

        return DB::table('sns_settings')
            ->whereIn('key', array_map(static fn (SnsSettingKey $key): string => $key->value, $keys))
            ->where('value', '<>', '')
            ->orderBy('key')
            ->get(['key', 'value'])
            ->map(static fn (object $row): array => ['label' => SnsSettingKey::from($row->key)->label(), 'html' => (string) $row->value])
            ->all();
    }

    private static function otherHostsNote(): string
    {
        $note = __('Images, fonts and @import load from this site only.');
        $others = OperatorCss::otherHosts((string) app(SnsSettingService::class)->get(SnsSettingKey::CustomCss));

        return $others === [] ? $note : $note.' '.__('Not loaded now: :urls', [
            'urls' => implode(', ', array_map(static fn (string $url): string => Str::limit($url, 100), array_slice(array_unique($others), 0, 10))),
        ]);
    }
}
