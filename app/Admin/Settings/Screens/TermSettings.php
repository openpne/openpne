<?php

declare(strict_types=1);

namespace App\Admin\Settings\Screens;

use App\Admin\Settings\FormScreen;
use App\Features\AdminOperations\SettingsSnapshot;
use App\Http\Middleware\SetLocale;
use App\Models\Member;
use App\Services\TermService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The names put in the place of `%name%` across the UI. The defaults ship with `lang/{locale}/terms.php`;
 * only what differs from them is stored.
 */
final class TermSettings extends FormScreen
{
    protected static int $navigationSort = 4;

    public static function getNavigationGroup(): string
    {
        return __('Whole site');
    }

    public static function getNavigationLabel(): string
    {
        return __('Term settings');
    }

    public function holds(): array
    {
        return [__('What %friends%, %communities%, %diaries% and other things are called')];
    }

    public function toProps(): array
    {
        $sections = [];
        foreach (SetLocale::SUPPORTED_LOCALES as $locale) {
            $terms = app(TermService::class)->getTerms($locale);
            $sections[] = [
                'title' => match ($locale) {
                    'ja' => '日本語 (ja)',
                    'en' => 'English (en)',
                    default => $locale,
                },
                'description' => __('Leave a field blank to fall back to the default value.'),
                'fields' => array_values(array_map(static fn (string $name, string $default): array => [
                    'name' => self::field($name, $locale),
                    'kind' => 'text',
                    'label' => self::caption($name),
                    'help' => null,
                    'partOf' => null,
                    'link' => null,
                    'value' => $terms[$name] ?? '',
                    'required' => false,
                    'email' => false,
                    'placeholder' => $default,
                    'maxLength' => 255,
                ], array_keys(TermService::defaults($locale)), TermService::defaults($locale))),
            ];
        }

        return [...$this->head(), 'sections' => $sections];
    }

    public function rules(): array
    {
        return array_fill_keys(array_keys($this->attributes()), ['sometimes', 'present', 'string', 'max:255']);
    }

    public function attributes(): array
    {
        $names = [];
        foreach (SetLocale::SUPPORTED_LOCALES as $locale) {
            foreach (array_keys(TermService::defaults($locale)) as $name) {
                $names[self::field($name, $locale)] = self::caption($name);
            }
        }

        return $names;
    }

    public function save(array $values, Member $actor): void
    {
        $before = SettingsSnapshot::of($this->storedValues(...));

        DB::transaction(function () use ($values): void {
            foreach (SetLocale::SUPPORTED_LOCALES as $locale) {
                foreach (TermService::defaults($locale) as $name => $default) {
                    $submitted = $values[self::field($name, $locale)] ?? null;
                    if ($submitted === null) {
                        continue;
                    }
                    $submitted = trim($submitted);

                    if ($submitted === '' || $submitted === $default) {
                        DB::table('term_overrides')->where('name', $name)->where('locale', $locale)->delete();

                        continue;
                    }

                    // One statement, not updateOrInsert: its existence check reads the snapshot, so a row
                    // another admin reset meanwhile was updated, not inserted, and the value dropped.
                    DB::table('term_overrides')->upsert(
                        ['name' => $name, 'locale' => $locale, 'value' => $submitted],
                        ['name', 'locale'],
                        ['value'],
                    );
                }
            }
        });

        app(TermService::class)->clearCache();
        $before->record(self::class, $actor);
    }

    /** @return array<string, string> what the site reads, so that dropping a row that held the default is no change */
    private function storedValues(): array
    {
        $values = [];
        foreach (SetLocale::SUPPORTED_LOCALES as $locale) {
            foreach (TermService::defaults($locale) as $name => $default) {
                $values[$name.':'.$locale] = $default;
            }
        }
        foreach (DB::table('term_overrides')->get(['name', 'locale', 'value']) as $row) {
            $values[$row->name.':'.$row->locale] = (string) $row->value;
        }

        return $values;
    }

    private static function field(string $name, string $locale): string
    {
        return "{$locale}__{$name}";
    }

    /** By the default in the language of the panel, as an override may have renamed it out of recognition. */
    private static function caption(string $name): string
    {
        return Str::ucfirst(TermService::defaults(app()->getLocale())[$name] ?? $name)." ({$name})";
    }
}
