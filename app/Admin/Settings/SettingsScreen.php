<?php

declare(strict_types=1);

namespace App\Admin\Settings;

use App\Admin\AdminApp;
use App\Features\AdminOperations\SettingsSnapshot;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\SettingGroup;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A screen of plain settings: a place in the sidebar and the settings of one {@see SettingGroup}. The page,
 * the save and the operation history are shared, and {@see AdminApp::SETTINGS} lists the screens.
 *
 * What the sidebar and the links to a screen ask has the names of a Filament page's methods, so
 * either kind can stand in the same list while the panel holds both.
 */
abstract class SettingsScreen
{
    /** Attempts at the save's transaction, for settings whose rows another flow locks. */
    protected const int SAVE_ATTEMPTS = 1;

    protected static int $navigationSort;

    protected static Heroicon $navigationIcon;

    /** The title of the page as well. */
    abstract public static function getNavigationLabel(): string;

    abstract public static function group(): SettingGroup;

    /** @return list<SettingSection> which together hold every setting of the group */
    abstract public function sections(): array;

    /** The last part of the address: `diary-settings` for DiarySettings. */
    final public static function slug(): string
    {
        return Str::kebab(class_basename(static::class));
    }

    final public static function getUrl(): string
    {
        return url('/admin/'.static::slug());
    }

    final public static function getNavigationGroup(): string
    {
        return __('Settings');
    }

    final public static function getNavigationSort(): int
    {
        return static::$navigationSort;
    }

    final public static function getNavigationIcon(): Heroicon
    {
        return static::$navigationIcon;
    }

    final public static function canAccess(): bool
    {
        return true;
    }

    /** @return list<class-string> screens to link to from the head of this one */
    public function links(): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    final public function toProps(): array
    {
        $settings = app(SnsSettingService::class);

        return [
            'title' => static::getNavigationLabel(),
            'url' => static::getUrl(),
            'links' => array_values(array_map(
                AdminApp::link(...),
                array_filter($this->links(), static fn (string $screen): bool => $screen::canAccess()),
            )),
            'sections' => array_map(
                static fn (SettingSection $section): array => $section->toProps(static fn (SettingField $field): mixed => $settings->get($field->key)),
                $this->sections(),
            ),
        ];
    }

    /** @return array<string, list<mixed>> `sometimes`, as a page opened before an update does not send a setting added since */
    final public function rules(): array
    {
        $rules = [];
        foreach ($this->fields() as $field) {
            $rules[$field->key->value] = ['sometimes', ...$field->rules];
        }

        return $rules;
    }

    /** @return array<string, string> */
    final public function attributes(): array
    {
        $names = [];
        foreach ($this->fields() as $field) {
            $names[$field->key->value] = $field->key->label();
        }

        return $names;
    }

    /** @param  array<string, mixed>  $values  validated */
    final public function save(array $values, Member $actor): void
    {
        $keys = array_map(static fn (SettingField $field) => $field->key, $this->fields());
        $before = SettingsSnapshot::ofSettings($keys);

        DB::transaction(function () use ($keys, $values): void {
            foreach ($keys as $key) {
                if (array_key_exists($key->value, $values)) {
                    DB::table('sns_settings')->upsert([['key' => $key->value, 'value' => $key->encode($key->coerce($values[$key->value]))]], ['key'], ['value']);
                }
            }
        }, attempts: static::SAVE_ATTEMPTS);

        app(SnsSettingService::class)->clearCache();
        $before->record(static::class, $actor);
    }

    /** @return list<SettingField> */
    private function fields(): array
    {
        return array_merge(...array_map(static fn (SettingSection $section): array => $section->fields, $this->sections()));
    }
}
