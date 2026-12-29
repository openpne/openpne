<?php

declare(strict_types=1);

namespace App\Admin\Settings\Screens;

use App\Admin\ClassicAppearance;
use App\Admin\Settings\FormScreen;
use App\Admin\Settings\SettingField;
use App\Admin\Settings\SettingSection;
use App\Features\AdminOperations\SettingsSnapshot;
use App\Features\Branding\Actions\SaveBrandingSettings;
use App\Files\ImageProcessingException;
use App\Files\ImageProcessorUnavailableException;
use App\Http\Requests\Concerns\PostImageRules;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\ClassicTheme;
use App\Support\ClassicThemes;
use App\Support\SnsSettingKey;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ThemeSettings extends FormScreen
{
    use ClassicAppearance;

    private const string REMOVE_LOGO = 'remove_classic_logo';

    protected static int $navigationSort = 0;

    public static function getNavigationLabel(): string
    {
        return __('Theme');
    }

    public function component(): string
    {
        return 'theme-settings';
    }

    public function places(): array
    {
        return [...parent::places(), [
            'label' => SnsSettingKey::ClassicLogoFile->label(),
            'url' => self::getUrl().'#'.SnsSettingKey::ClassicLogoFile->value,
            'words' => '',
        ]];
    }

    public function toProps(): array
    {
        $theme = app(SnsSettingService::class)->get(SnsSettingKey::ClassicTheme);

        return [
            ...$this->head(),
            'sections' => [SettingSection::of($this->themeField())->toProps(static fn (): mixed => $theme)],
            'logo' => [
                'label' => SnsSettingKey::ClassicLogoFile->label(),
                'stored' => classic_logo_url() !== null,
                'headers' => $this->headers(),
            ],
        ];
    }

    public function rules(): array
    {
        return [
            SnsSettingKey::ClassicTheme->value => ['sometimes', ...$this->themeField()->rules],
            SnsSettingKey::ClassicLogoFile->value => ['sometimes', ...PostImageRules::imageRule()],
            self::REMOVE_LOGO => ['sometimes', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return [
            SnsSettingKey::ClassicTheme->value => SnsSettingKey::ClassicTheme->label(),
            SnsSettingKey::ClassicLogoFile->value => SnsSettingKey::ClassicLogoFile->label(),
        ];
    }

    public function save(array $values, Member $actor): void
    {
        $before = SettingsSnapshot::ofSettings([SnsSettingKey::ClassicTheme, SnsSettingKey::ClassicLogoFile]);

        // The logo first: a refused picture stops the save before the theme changes under it.
        $logo = $values[SnsSettingKey::ClassicLogoFile->value] ?? null;
        if ($logo instanceof UploadedFile || ($values[self::REMOVE_LOGO] ?? false)) {
            try {
                app(SaveBrandingSettings::class)(null, [SnsSettingKey::ClassicLogoFile->value => $logo]);
            } catch (ImageProcessingException|ImageProcessorUnavailableException $e) {
                throw ValidationException::withMessages([SnsSettingKey::ClassicLogoFile->value => $e::userMessage()]);
            }
        }

        $key = SnsSettingKey::ClassicTheme;
        if (array_key_exists($key->value, $values)) {
            DB::table('sns_settings')->upsert([['key' => $key->value, 'value' => $key->encode($key->coerce($values[$key->value]))]], ['key'], ['value']);
        }

        // One whose package is gone is shown as the default skin, and a save accepts what is shown.
        DB::table('sns_settings')->where('key', $key->value)->whereNotIn('value', ['', ...array_keys(ClassicThemes::all())])->update(['value' => '']);

        app(SnsSettingService::class)->clearCache();
        $before->record(self::class, $actor);
    }

    private function themeField(): SettingField
    {
        $themes = array_map(static fn (ClassicTheme $theme): array => array_filter([
            'label' => $theme->name,
            'description' => implode(' — ', array_filter([$theme->description, $theme->author], static fn (string $part): bool => $part !== '')),
        ], static fn (string $part): bool => $part !== ''), ClassicThemes::all());

        return SettingField::choice(SnsSettingKey::ClassicTheme, ['' => ['label' => __('OpenPNE 3 default skin')]] + $themes)
            ->help(__('The cerulean themes load a font from Google Fonts in every visitor\'s browser.'));
    }

    /**
     * The header with the stored logo under each theme, as pages to be framed: the theme's stylesheets
     * style only their frame, never the admin page.
     *
     * @return list<array{theme: string, frames: list<array{label: string|null, title: string, height: int, html: string}>}>
     */
    private function headers(): array
    {
        return array_map(static fn (?ClassicTheme $theme): array => [
            'theme' => $theme === null ? '' : $theme->dir,
            'frames' => array_map(static fn (array $bar): array => [
                'label' => $bar['label'],
                'title' => $bar['label'] === null ? __('Header preview') : __('Header preview: :page', ['page' => $bar['label']]),
                'height' => $bar['height'],
                'html' => view('admin.classic-header', [
                    'theme' => $theme,
                    'logoUrl' => classic_logo_url(),
                    'customCssUrl' => classic_custom_css_url(),
                    'snsName' => sns_name(),
                    'inverse' => $bar['inverse'],
                ])->render(),
            ], $theme === null
                ? [['label' => null, 'inverse' => false, 'height' => 80]]
                : [['label' => __('Most pages'), 'inverse' => false, 'height' => 48], ['label' => __('Another member\'s pages'), 'inverse' => true, 'height' => 48]]),
        ], [null, ...array_values(ClassicThemes::all())]);
    }
}
