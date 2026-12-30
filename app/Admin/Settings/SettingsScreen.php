<?php

declare(strict_types=1);

namespace App\Admin\Settings;

use App\Features\AdminOperations\SettingsSnapshot;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\OperatorText;
use App\Support\OperatorTextFormat;
use App\Support\SettingGroup;
use Illuminate\Support\Facades\DB;

/** A screen of plain settings: the settings of its {@see SettingGroup}s. The page, the save and the operation history are shared. */
abstract class SettingsScreen extends FormScreen
{
    /** Attempts at the save's transaction, for settings whose rows another flow locks. */
    protected const int SAVE_ATTEMPTS = 1;

    /** @return list<SettingGroup> */
    abstract public static function groups(): array;

    /** @return list<SettingSection> which together hold every setting of the groups that has an effect on this site */
    abstract public function sections(): array;

    /** @return array<string, mixed> what a page of its own draws besides the settings */
    protected function extraProps(): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    final public function toProps(): array
    {
        $settings = app(SnsSettingService::class);

        return [
            ...$this->head(),
            'sections' => array_map(
                static fn (SettingSection $section): array => $section->toProps(static fn (SettingField $field): mixed => $settings->get($field->key)),
                $this->sections(),
            ),
            ...$this->extraProps(),
        ];
    }

    /** @return array<string, list<mixed>> `sometimes`, as a page opened before an update does not send a setting added since */
    final public function rules(): array
    {
        $rules = [];
        foreach ($this->fields() as $field) {
            $rules[$field->key->value] = ['sometimes', ...$field->rules];
            if ($field->format !== null) {
                $rules[$field->format->value] = ['sometimes', OperatorText::formatRule(app(SnsSettingService::class), $field->key)];
            }
        }

        return $rules;
    }

    /** @return array<string, string> */
    final public function attributes(): array
    {
        $names = [];
        foreach ($this->fields() as $field) {
            foreach ([$field->key, $field->format] as $key) {
                if ($key !== null) {
                    $names[$key->value] = $key->label();
                }
            }
        }

        return $names;
    }

    /** @param  array<string, mixed>  $values  validated */
    final public function save(array $values, Member $actor): void
    {
        $fields = $this->fields();
        $before = SettingsSnapshot::ofSettings(array_merge(...array_map(static fn (SettingField $field): array => array_filter([$field->key, $field->format]), $fields)));

        DB::transaction(function () use ($fields, $values): void {
            foreach ($fields as $field) {
                $key = $field->key;
                if (array_key_exists($key->value, $values)) {
                    if (($format = $field->format) !== null) {
                        // Before the text, as ProposableSetting::change() locks them. A page opened before there was a choice sends the text alone, and that is Markdown.
                        $written = $format->coerce($values[$format->value] ?? OperatorTextFormat::Markdown);
                        DB::table('sns_settings')->upsert([['key' => $format->value, 'value' => $format->encode($written)]], ['key'], ['value']);
                    }
                    DB::table('sns_settings')->upsert([['key' => $key->value, 'value' => $key->encode($key->coerce($values[$key->value]))]], ['key'], ['value']);
                } elseif ($field->storedByAnySave) {
                    DB::table('sns_settings')->insertOrIgnore(['key' => $key->value, 'value' => $key->encode($key->default())]);
                }
            }
        }, attempts: static::SAVE_ATTEMPTS);

        $this->clearCaches();
        $before->record(static::class, $actor);
    }

    protected function clearCaches(): void
    {
        app(SnsSettingService::class)->clearCache();
    }

    /** @return list<SettingField> */
    final public function fields(): array
    {
        return array_merge(...array_map(static fn (SettingSection $section): array => $section->fields, $this->sections()));
    }
}
